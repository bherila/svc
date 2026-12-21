<?php

namespace Tests\Unit\Requests;

use App\Support\Requests\OperatorRequestTab;
use App\Support\Requests\PortalRequestTab;
use App\Support\Requests\RequestBudgetBand;
use App\Support\Requests\RequestCounts;
use App\Support\Requests\RequestEventType;
use App\Support\Requests\RequestKind;
use App\Support\Requests\RequestPriority;
use App\Support\Requests\RequestProgress;
use App\Support\Requests\RequestSide;
use App\Support\Requests\RequestStatus;
use App\Support\Requests\RequestStep;
use App\Support\Requests\RequestTransition;
use PHPUnit\Framework\TestCase;

/**
 * The request lifecycle as data: the transition table, who a status waits on,
 * the progress steps, the tabs and the counts. All database-free.
 */
final class RequestLifecycleTableTest extends TestCase
{
    /**
     * The whole table, written out once more by hand: every status crossed
     * with every transition, so a change to either is a deliberate edit here.
     *
     * @var array<string, list<string>>
     */
    private const ALLOWED = [
        'review' => ['submitted'],
        'ask' => ['submitted', 'reviewing'],
        'approve' => ['reviewing'],
        'start' => ['approved'],
        'deliver' => ['in_progress'],
        'close' => ['delivered'],
        'decline' => ['submitted', 'reviewing', 'needs_info'],
        'reopen' => ['closed', 'declined', 'withdrawn'],
        'withdraw' => ['submitted', 'needs_info', 'reviewing', 'proposal_sent'],
    ];

    private const TARGETS = [
        'review' => 'reviewing',
        'ask' => 'needs_info',
        'approve' => 'approved',
        'start' => 'in_progress',
        'deliver' => 'delivered',
        'close' => 'closed',
        'decline' => 'declined',
        'reopen' => 'reviewing',
        'withdraw' => 'withdrawn',
    ];

    public function test_every_status_and_transition_pair_matches_the_table(): void
    {
        $this->assertSame(array_keys(self::ALLOWED), array_map(static fn (RequestTransition $t): string => $t->value, RequestTransition::cases()));

        foreach (RequestTransition::cases() as $transition) {
            foreach (RequestStatus::cases() as $status) {
                $this->assertSame(
                    in_array($status->value, self::ALLOWED[$transition->value], true),
                    $transition->allowsFrom($status),
                    $transition->value.' from '.$status->value,
                );
            }
            $this->assertSame(self::TARGETS[$transition->value], $transition->target()->value, $transition->value);
            $this->assertNotContains($transition->target(), $transition->fromStatuses(), $transition->value.' must change the status');
        }
    }

    public function test_only_withdraw_is_the_clients_and_ask_and_decline_need_words(): void
    {
        foreach (RequestTransition::cases() as $transition) {
            $this->assertSame($transition === RequestTransition::Withdraw ? RequestSide::Client : RequestSide::Workspace, $transition->side(), $transition->value);
            $needsWords = in_array($transition, [RequestTransition::Ask, RequestTransition::Decline], true);
            $this->assertSame($needsWords, $transition->requiresMessage(), $transition->value);
            $this->assertSame($needsWords, $transition->messageLabel() !== null, $transition->value);
            $this->assertNotSame('', $transition->label());
            $this->assertNotSame('', $transition->description());
            $this->assertNotSame('', $transition->pastTense());
            $this->assertContains($transition->tone(), ['default', 'primary', 'destructive']);
        }
        $this->assertSame(['withdraw'], RequestTransition::valuesFor(RequestSide::Client));
        $this->assertCount(8, RequestTransition::valuesFor(RequestSide::Workspace));
    }

    public function test_nothing_reaches_proposal_sent_in_this_slice_but_a_client_may_withdraw_from_it(): void
    {
        foreach (RequestTransition::cases() as $transition) {
            $this->assertNotSame(RequestStatus::ProposalSent, $transition->target());
        }
        $this->assertSame([RequestTransition::Withdraw], RequestStatus::ProposalSent->transitionsFor(RequestSide::Client));
        $this->assertSame([], RequestStatus::ProposalSent->transitionsFor(RequestSide::Workspace));
        $this->assertSame('Proposal sent', RequestStatus::ProposalSent->label());
    }

    public function test_each_status_offers_at_most_one_primary_action_per_side(): void
    {
        foreach (RequestStatus::cases() as $status) {
            foreach (RequestSide::cases() as $side) {
                $primary = array_filter($status->transitionsFor($side), static fn (RequestTransition $t): bool => $t->tone() === 'primary');
                $this->assertLessThanOrEqual(1, count($primary), $status->value.' for '.$side->value);
            }
        }
        $this->assertSame(['review', 'ask', 'decline'], array_map(static fn (RequestTransition $t): string => $t->value, RequestStatus::Submitted->transitionsFor(RequestSide::Workspace)));
        $this->assertSame(['decline'], array_map(static fn (RequestTransition $t): string => $t->value, RequestStatus::NeedsInfo->transitionsFor(RequestSide::Workspace)));
        $this->assertSame(['reopen'], array_map(static fn (RequestTransition $t): string => $t->value, RequestStatus::Withdrawn->transitionsFor(RequestSide::Workspace)));
        $this->assertSame([], RequestStatus::Approved->transitionsFor(RequestSide::Client));
    }

    public function test_waiting_on_is_derived_from_the_status(): void
    {
        $expected = [
            'submitted' => 'workspace', 'needs_info' => 'client', 'reviewing' => 'workspace', 'proposal_sent' => 'client',
            'approved' => 'workspace', 'in_progress' => 'workspace', 'delivered' => 'workspace',
            'closed' => null, 'declined' => null, 'withdrawn' => null,
        ];
        foreach (RequestStatus::cases() as $status) {
            $this->assertSame($expected[$status->value], $status->waitingOn()?->value, $status->value);
            $this->assertSame($expected[$status->value] === null, $status->isFinished(), $status->value);
            $this->assertNotSame('', $status->label());
        }
    }

    public function test_the_waiting_label_names_the_other_side_and_calls_the_viewers_own_you(): void
    {
        $this->assertSame('You', RequestProgress::waitingOnLabel(RequestSide::Client, RequestSide::Client, 'Acme', 'Example Studio'));
        $this->assertSame('Example Studio', RequestProgress::waitingOnLabel(RequestSide::Workspace, RequestSide::Client, 'Acme', 'Example Studio'));
        $this->assertSame('Acme', RequestProgress::waitingOnLabel(RequestSide::Client, RequestSide::Workspace, 'Acme', 'Example Studio'));
        $this->assertSame('You', RequestProgress::waitingOnLabel(RequestSide::Workspace, RequestSide::Workspace, 'Acme', 'Example Studio'));
        $this->assertNull(RequestProgress::waitingOnLabel(null, RequestSide::Workspace, 'Acme', 'Example Studio'));
    }

    public function test_steps_follow_the_status_and_show_proposal_sent_only_while_at_it(): void
    {
        $this->assertSame(
            ['submitted' => 'done', 'reviewed' => 'done', 'proposal_sent' => 'current', 'approved' => 'upcoming', 'in_progress' => 'upcoming', 'delivered' => 'upcoming'],
            $this->states(RequestStatus::ProposalSent, RequestStep::Reviewed),
        );
        $this->assertSame(
            ['submitted' => 'current', 'reviewed' => 'upcoming', 'approved' => 'upcoming', 'in_progress' => 'upcoming', 'delivered' => 'upcoming'],
            $this->states(RequestStatus::Submitted, RequestStep::Submitted),
        );
        foreach ([RequestStatus::Reviewing, RequestStatus::NeedsInfo] as $status) {
            $this->assertSame(
                ['submitted' => 'done', 'reviewed' => 'current', 'approved' => 'upcoming', 'in_progress' => 'upcoming', 'delivered' => 'upcoming'],
                $this->states($status, RequestStep::Reviewed),
            );
        }
        $this->assertSame(
            ['submitted' => 'done', 'reviewed' => 'done', 'approved' => 'done', 'in_progress' => 'current', 'delivered' => 'upcoming'],
            $this->states(RequestStatus::InProgress, RequestStep::InProgress),
        );
        $this->assertSame(
            ['submitted' => 'done', 'reviewed' => 'done', 'approved' => 'done', 'in_progress' => 'done', 'delivered' => 'done'],
            $this->states(RequestStatus::Closed, RequestStep::Delivered),
        );
        // Ended early: the steps it reached, and no current step.
        $this->assertSame(
            ['submitted' => 'done', 'reviewed' => 'done', 'approved' => 'upcoming', 'in_progress' => 'upcoming', 'delivered' => 'upcoming'],
            $this->states(RequestStatus::Declined, RequestStep::Reviewed),
        );
        $this->assertSame(
            ['submitted' => 'done', 'reviewed' => 'upcoming', 'approved' => 'upcoming', 'in_progress' => 'upcoming', 'delivered' => 'upcoming'],
            $this->states(RequestStatus::Withdrawn, RequestStep::Submitted),
        );
        foreach (RequestStatus::cases() as $status) {
            $steps = RequestProgress::steps($status, RequestStep::Submitted);
            $this->assertLessThanOrEqual(1, count(array_filter($steps, static fn (array $s): bool => $s['state'] === 'current')), $status->value);
        }
        // Each step carries the label it is shown with.
        $this->assertSame(
            [
                ['key' => 'submitted', 'label' => 'Submitted', 'state' => 'done'],
                ['key' => 'reviewed', 'label' => 'Reviewed', 'state' => 'done'],
                ['key' => 'proposal_sent', 'label' => 'Proposal sent', 'state' => 'current'],
                ['key' => 'approved', 'label' => 'Approved', 'state' => 'upcoming'],
                ['key' => 'in_progress', 'label' => 'In progress', 'state' => 'upcoming'],
                ['key' => 'delivered', 'label' => 'Delivered', 'state' => 'upcoming'],
            ],
            RequestProgress::steps(RequestStatus::ProposalSent, RequestStep::Reviewed),
        );
    }

    public function test_steps_are_ordered_by_distinct_positions(): void
    {
        // Distinct positions are what let a step before the current one read as
        // done and the current one alone as current.
        $this->assertSame(
            ['submitted' => 0, 'reviewed' => 1, 'proposal_sent' => 2, 'approved' => 3, 'in_progress' => 4, 'delivered' => 5],
            array_combine(
                array_map(static fn (RequestStep $step): string => $step->value, RequestStep::cases()),
                array_map(static fn (RequestStep $step): int => $step->position(), RequestStep::cases()),
            ),
        );
    }

    public function test_the_furthest_step_reached_comes_from_the_stored_moments(): void
    {
        $this->assertSame(RequestStep::Submitted, RequestProgress::reached(false, false, false, false));
        $this->assertSame(RequestStep::Reviewed, RequestProgress::reached(true, false, false, false));
        $this->assertSame(RequestStep::Approved, RequestProgress::reached(true, true, false, false));
        $this->assertSame(RequestStep::InProgress, RequestProgress::reached(true, true, true, false));
        $this->assertSame(RequestStep::Delivered, RequestProgress::reached(true, true, true, true));
    }

    public function test_tabs_partition_the_statuses_as_each_side_reads_them(): void
    {
        $this->assertSame(['submitted', 'reviewing', 'approved', 'delivered'], $this->values(OperatorRequestTab::NeedsUs->statuses()));
        $this->assertSame(['needs_info', 'proposal_sent'], $this->values(OperatorRequestTab::WaitingOnClient->statuses()));
        $this->assertSame(['in_progress'], $this->values(OperatorRequestTab::InProgress->statuses()));
        $this->assertSame(['closed', 'declined', 'withdrawn'], $this->values(OperatorRequestTab::Closed->statuses()));
        $this->assertSame(RequestStatus::values(), $this->values(OperatorRequestTab::All->statuses()));
        $partitioned = [...OperatorRequestTab::NeedsUs->statuses(), ...OperatorRequestTab::WaitingOnClient->statuses(), ...OperatorRequestTab::InProgress->statuses(), ...OperatorRequestTab::Closed->statuses()];
        $this->assertEqualsCanonicalizing(RequestStatus::values(), $this->values($partitioned));

        $this->assertSame(['submitted', 'needs_info', 'reviewing', 'proposal_sent', 'approved', 'in_progress', 'delivered'], $this->values(PortalRequestTab::Open->statuses()));
        $this->assertSame(['needs_info', 'proposal_sent'], $this->values(PortalRequestTab::Waiting->statuses()));
        $this->assertSame(['closed', 'declined', 'withdrawn'], $this->values(PortalRequestTab::Closed->statuses()));

        $this->assertSame(OperatorRequestTab::NeedsUs, OperatorRequestTab::fromQuery(null));
        $this->assertSame(OperatorRequestTab::NeedsUs, OperatorRequestTab::fromQuery('nonsense'));
        $this->assertSame(OperatorRequestTab::Closed, OperatorRequestTab::fromQuery('closed'));
        $this->assertSame(PortalRequestTab::Open, PortalRequestTab::fromQuery(['waiting']));
        $this->assertSame(PortalRequestTab::Waiting, PortalRequestTab::fromQuery('waiting'));
        $this->assertSame('Waiting on you', PortalRequestTab::Waiting->label());
        $this->assertSame('Open', PortalRequestTab::Open->label());
        $this->assertSame('Closed', PortalRequestTab::Closed->label());
    }

    public function test_a_tab_answers_whether_it_holds_one_status(): void
    {
        foreach (OperatorRequestTab::cases() as $tab) {
            foreach (RequestStatus::cases() as $status) {
                $this->assertSame(in_array($status, $tab->statuses(), true), $tab->contains($status), $tab->value.' '.$status->value);
            }
        }
        foreach (PortalRequestTab::cases() as $tab) {
            foreach (RequestStatus::cases() as $status) {
                $this->assertSame(in_array($status, $tab->statuses(), true), $tab->contains($status), $tab->value.' '.$status->value);
            }
        }
        $this->assertTrue(OperatorRequestTab::NeedsUs->contains(RequestStatus::Delivered));
        $this->assertFalse(OperatorRequestTab::NeedsUs->contains(RequestStatus::InProgress));
        $this->assertTrue(PortalRequestTab::Waiting->contains(RequestStatus::ProposalSent));
        $this->assertFalse(PortalRequestTab::Open->contains(RequestStatus::Withdrawn));
    }

    public function test_counts_classify_without_the_database_and_say_which_kind_of_nothing(): void
    {
        $counts = new RequestCounts(['submitted' => 2, 'reviewing' => 1, 'needs_info' => 3, 'in_progress' => 4, 'closed' => 5]);

        $this->assertSame(['submitted' => 2, 'waiting_on_us' => 7, 'waiting_on_client' => 3, 'in_progress' => 4], $counts->operatorHeadline());
        $this->assertSame(15, $counts->total());
        $this->assertSame(3, $counts->sum(OperatorRequestTab::NeedsUs->statuses()));
        $this->assertNull($counts->emptyKind(false));
        $this->assertSame('none_in_tab', $counts->emptyKind(true));
        $this->assertSame('none_yet', (new RequestCounts([]))->emptyKind(true));
        $this->assertSame(3, $counts->of(RequestStatus::NeedsInfo));
        $this->assertSame(0, $counts->of(RequestStatus::Delivered));
    }

    public function test_counts_move_rows_between_statuses_and_keep_the_rest(): void
    {
        $counts = new RequestCounts(['proposal_sent' => 5, 'reviewing' => 1, 'closed' => 2]);
        $moved = $counts->withMoved(RequestStatus::ProposalSent, RequestStatus::Reviewing, 2);

        $this->assertSame([3, 3, 2, 8], [$moved->of(RequestStatus::ProposalSent), $moved->of(RequestStatus::Reviewing), $moved->of(RequestStatus::Closed), $moved->total()]);
        $this->assertSame(5, $counts->of(RequestStatus::ProposalSent));
        // A status nothing was read in yet starts from none.
        $this->assertSame(1, (new RequestCounts(['proposal_sent' => 1]))->withMoved(RequestStatus::ProposalSent, RequestStatus::Reviewing, 1)->of(RequestStatus::Reviewing));
    }

    public function test_the_statuses_waiting_on_a_side_are_a_list(): void
    {
        $this->assertSame([RequestStatus::NeedsInfo, RequestStatus::ProposalSent], RequestStatus::waitingOnSide(RequestSide::Client));
        $this->assertSame(
            [RequestStatus::Submitted, RequestStatus::Reviewing, RequestStatus::Approved, RequestStatus::InProgress, RequestStatus::Delivered],
            RequestStatus::waitingOnSide(RequestSide::Workspace),
        );
    }

    public function test_event_sentences_read_from_what_the_event_stored(): void
    {
        $this->assertSame('Dana submitted this request', RequestEventType::Submitted->summary('Dana', null, RequestStatus::Submitted));
        $this->assertSame('Sam asked for more information', RequestEventType::Transitioned->summary('Sam', 'ask', RequestStatus::NeedsInfo));
        $this->assertSame('Sam moved this to Approved', RequestEventType::Transitioned->summary('Sam', 'gone', RequestStatus::Approved));
        $this->assertSame('Dana replied, so this moved back to Reviewing', RequestEventType::Returned->summary('Dana', null, RequestStatus::Reviewing));
        $this->assertSame('Sam assigned this to Priya', RequestEventType::Assigned->summary('Sam', 'Priya', null));
        $this->assertSame('Sam removed the assignee', RequestEventType::Unassigned->summary('Sam', null, null));
        $this->assertSame('Sam updated the details', RequestEventType::Updated->summary('Sam', null, null));
        // A missing detail or status still reads as a sentence.
        $this->assertSame('Sam moved this to a new status', $this->withoutNotices(static fn (): string => RequestEventType::Transitioned->summary('Sam', null, null)));
        $this->assertSame('Dana replied, so this moved back to Reviewing', RequestEventType::Returned->summary('Dana', null, null));
        $this->assertSame('Dana replied, so this moved back to Submitted', RequestEventType::Returned->summary('Dana', null, RequestStatus::Submitted));
        $this->assertSame('Sam assigned this to someone', RequestEventType::Assigned->summary('Sam', null, null));

        $internal = [];
        foreach (RequestEventType::cases() as $type) {
            $internal[$type->value] = $type->isInternal();
        }
        $this->assertSame(
            [
                'submitted' => false, 'transitioned' => false, 'returned' => false, 'assigned' => true, 'unassigned' => true, 'updated' => false,
                'proposal_drafted' => true, 'proposal_sent' => false, 'proposal_accepted' => false,
                'proposal_declined' => false, 'proposal_withdrawn' => false, 'proposal_discarded' => true, 'proposal_expired' => false,
            ],
            $internal,
        );
    }

    public function test_choices_carry_labels_for_the_wire_values(): void
    {
        $this->assertSame(['proposal', 'feature', 'change', 'implementation', 'support', 'question'], RequestKind::values());
        $this->assertSame('Get a scoped, priced proposal before deciding', RequestKind::Proposal->description());
        $this->assertSame(['low', 'normal', 'urgent'], RequestPriority::values());
        $this->assertSame(['under_1k', '1k_5k', '5k_15k', '15k_50k', 'over_50k'], RequestBudgetBand::values());
        $this->assertSame(
            ['Under $1,000', '$1,000 – $5,000', '$5,000 – $15,000', '$15,000 – $50,000', 'Over $50,000'],
            array_map(static fn (RequestBudgetBand $band): string => $band->label(), RequestBudgetBand::cases()),
        );
        foreach (RequestKind::cases() as $kind) {
            $this->assertNotSame('', $kind->label());
        }
        $this->assertSame(
            [
                'Get a scoped, priced proposal before deciding',
                'Something new added to what we built for you',
                'Change how something already works',
                'Set up or roll out something you already have',
                'Help with a problem or something that is broken',
                'Advice, or a question about the work',
            ],
            array_map(static fn (RequestKind $kind): string => $kind->description(), RequestKind::cases()),
        );
    }

    /**
     * Runs a call with notices and deprecations raised as errors, so passing a
     * null where PHP wants a string shows up here instead of in the log.
     *
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function withoutNotices(callable $call): mixed
    {
        set_error_handler(static function (int $level, string $message): never {
            throw new \ErrorException($message, 0, $level);
        });
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }

    /** @return array<string, string> */
    private function states(RequestStatus $status, RequestStep $reached): array
    {
        $states = [];
        foreach (RequestProgress::steps($status, $reached) as $step) {
            $states[$step['key']] = $step['state'];
        }

        return $states;
    }

    /**
     * @param  list<RequestStatus>  $statuses
     * @return list<string>
     */
    private function values(array $statuses): array
    {
        return array_map(static fn (RequestStatus $status): string => $status->value, $statuses);
    }
}
