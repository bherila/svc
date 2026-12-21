<?php

namespace Tests\Unit\Requests;

use App\Models\ClientAgreement;
use App\Models\ClientProposal;
use App\Models\ClientProposalItem;
use App\Models\ClientRequest;
use App\Services\Billing\AgreementBillingRateResolver;
use App\Services\Billing\Balances\ClosingBalance;
use App\Services\Billing\Balances\MonthSummary;
use App\Services\Billing\Balances\OpeningBalance;
use App\Services\Requests\RequestProposals;
use App\Services\Requests\RequestWorkflow;
use App\Support\Billing\ChargeCadence;
use App\Support\Requests\RequestBudgetBand;
use App\Support\Requests\RequestEventType;
use App\Support\Requests\RequestStatus;
use App\Support\Requests\WorkBasis;
use App\Support\Requests\WorkDestination;
use ErrorException;
use Generator;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The database-free parts of a request's proposal and of "where the work
 * goes": how a project's agreement reads, what a proposal moves the request
 * to, the prefill, and the billing summary.
 */
#[CoversClass(WorkDestination::class)]
#[CoversClass(RequestProposals::class)]
#[CoversClass(AgreementBillingRateResolver::class)]
#[CoversClass(RequestEventType::class)]
final class RequestProposalLogicTest extends TestCase
{
    public function test_an_agreement_is_a_retainer_only_when_it_grants_hours_on_a_repeating_cycle(): void
    {
        $this->assertSame(WorkBasis::Retainer, WorkDestination::basis($this->agreement(['billing_cadence' => 'monthly', 'retainer_minutes' => 600])));
        $this->assertSame(WorkBasis::Retainer, WorkDestination::basis($this->agreement(['billing_cadence' => 'quarterly', 'period_retainer_minutes' => 1800])));
        // No cadence set still bills monthly.
        $this->assertSame(WorkBasis::Retainer, WorkDestination::basis($this->agreement(['retainer_minutes' => 600])));
        // Hours on a one-time agreement are no retainer: the hourly rate, else the fixed price, decides.
        $this->assertSame(WorkBasis::Hourly, WorkDestination::basis($this->agreement(['billing_cadence' => 'one_time', 'retainer_minutes' => 600, 'hourly_rate_amount' => 15000])));
        $this->assertSame(WorkBasis::FixedFee, WorkDestination::basis($this->agreement(['billing_cadence' => 'one_time', 'retainer_minutes' => 600])));
        $this->assertSame(WorkBasis::Hourly, WorkDestination::basis($this->agreement(['billing_cadence' => 'monthly', 'hourly_rate_amount' => 0])));
        $this->assertSame(WorkBasis::FixedFee, WorkDestination::basis($this->agreement(['billing_cadence' => 'monthly'])));
    }

    public function test_hours_read_as_a_person_writes_them(): void
    {
        $this->assertSame('10', WorkDestination::hours(10.0));
        $this->assertSame('6.5', WorkDestination::hours(6.5));
        $this->assertSame('6.25', WorkDestination::hours(6.25));
        $this->assertSame('0.33', WorkDestination::hours(1 / 3));
        $this->assertSame('0', WorkDestination::hours(-2.5));
        $this->assertSame('0', WorkDestination::hours(0.001));
        $this->assertSame('100', WorkDestination::hours(100.0));
        // Rounded once, to two places: 0.1249 is 0.12, not 0.125 rounded again to 0.13.
        $this->assertSame('0.12', WorkDestination::hours(0.1249));
        $this->assertSame('0.13', WorkDestination::hours(0.125));
    }

    public function test_each_basis_is_described_and_says_when_it_would_not_pay(): void
    {
        $none = WorkDestination::describe('p-1', null, null);
        $this->assertSame(['project' => 'p-1', 'agreement' => null, 'terms' => 'No agreement bills this project', 'hourly_rate' => null,
            'not_covered' => 'Nothing would bill this work yet. Send a proposal to agree how it is paid for.'], $none->toArray());

        $hourly = WorkDestination::describe('p-2', $this->agreement(['title' => 'Hourly terms', 'hourly_rate_amount' => 15000, 'currency' => 'usd']), null);
        $this->assertSame(['project' => 'p-2', 'agreement' => 'Hourly terms', 'terms' => null,
            'hourly_rate' => ['amount' => 15000, 'currency' => 'USD'], 'not_covered' => null], $hourly->toArray());

        $fixed = WorkDestination::describe('p-3', $this->agreement(['title' => 'Launch build', 'billing_cadence' => 'one_time']), null);
        $this->assertSame('Launch build', $fixed->agreement);
        $this->assertSame('Fixed fee — out of scope', $fixed->terms);
        $this->assertNull($fixed->hourlyRate);
        $this->assertSame('A fixed fee pays for the work it was sold for. Send a proposal for this extra work.', $fixed->notCovered);

        $retainer = $this->agreement(['title' => 'Support retainer', 'billing_cadence' => 'monthly', 'retainer_minutes' => 600]);
        $room = WorkDestination::describe('p-4', $retainer, $this->month(unused: 3.0, rollover: 4.0, negative: 0.5, available: 12.0));
        $this->assertSame(['project' => 'p-4', 'agreement' => 'Support retainer', 'terms' => '6.5 of 12 h left this month', 'hourly_rate' => null, 'not_covered' => null], $room->toArray());

        $spent = WorkDestination::describe('p-4', $retainer, $this->month(unused: 0.0, rollover: 0.0, negative: 2.0, available: 10.0));
        $this->assertSame('0 of 10 h left this month', $spent->terms);
        $this->assertSame('This retainer has no hours left this month. Send a proposal for the extra work.', $spent->notCovered);
        // Exactly nothing left is not room for more.
        $this->assertNotNull(WorkDestination::describe('p-4', $retainer, $this->month(unused: 1.0, rollover: 0.0, negative: 1.0, available: 10.0))->notCovered);
        $this->assertNull(WorkDestination::describe('p-4', $retainer, $this->month(unused: 0.25, rollover: 0.0, negative: 0.0, available: 10.0))->notCovered);

        $empty = WorkDestination::describe('p-4', $retainer, null);
        $this->assertSame('Retainer — no hours this month', $empty->terms);
        $this->assertSame('This retainer grants no hours this month. Send a proposal for the extra work.', $empty->notCovered);
    }

    public function test_a_proposal_moves_a_request_only_forward(): void
    {
        $sent = [];
        $accepted = [];
        $fellThrough = [];
        foreach (RequestStatus::cases() as $status) {
            $sent[$status->value] = RequestWorkflow::afterProposalSent($status)->value;
            $accepted[$status->value] = RequestWorkflow::afterProposalAccepted($status)->value;
            $fellThrough[$status->value] = RequestWorkflow::afterProposalFellThrough($status)->value;
        }
        $this->assertSame([
            'submitted' => 'proposal_sent', 'needs_info' => 'proposal_sent', 'reviewing' => 'proposal_sent', 'proposal_sent' => 'proposal_sent',
            'approved' => 'approved', 'in_progress' => 'in_progress', 'delivered' => 'delivered',
            'closed' => 'closed', 'declined' => 'declined', 'withdrawn' => 'withdrawn',
        ], $sent);
        $this->assertSame([
            'submitted' => 'approved', 'needs_info' => 'approved', 'reviewing' => 'approved', 'proposal_sent' => 'approved',
            'approved' => 'approved', 'in_progress' => 'in_progress', 'delivered' => 'delivered',
            'closed' => 'closed', 'declined' => 'declined', 'withdrawn' => 'withdrawn',
        ], $accepted);
        // Only a request waiting on the proposal goes back; a finished one is never reopened.
        $this->assertSame([
            'submitted' => 'submitted', 'needs_info' => 'needs_info', 'reviewing' => 'reviewing', 'proposal_sent' => 'reviewing',
            'approved' => 'approved', 'in_progress' => 'in_progress', 'delivered' => 'delivered',
            'closed' => 'closed', 'declined' => 'declined', 'withdrawn' => 'withdrawn',
        ], $fellThrough);
    }

    public function test_proposal_events_read_as_sentences(): void
    {
        $this->assertSame('Sam drafted a proposal: SSO build', RequestEventType::ProposalDrafted->summary('Sam', 'SSO build', null));
        $this->assertSame('Sam drafted a proposal', RequestEventType::ProposalDrafted->summary('Sam', '', null));
        $this->assertSame('Sam sent a proposal: SSO build', RequestEventType::ProposalSent->summary('Sam', 'SSO build', RequestStatus::ProposalSent));
        $this->assertSame('Sam sent a proposal', RequestEventType::ProposalSent->summary('Sam', null, null));
        $this->assertSame('Dana accepted the proposal, so this request is approved', RequestEventType::ProposalAccepted->summary('Dana', 'SSO build', RequestStatus::Approved));
        $this->assertSame('Dana accepted the proposal', RequestEventType::ProposalAccepted->summary('Dana', 'SSO build', null));
        $this->assertSame('Dana accepted the proposal', RequestEventType::ProposalAccepted->summary('Dana', 'SSO build', RequestStatus::InProgress));
        $this->assertSame('Dana declined the proposal, so this moved back to Reviewing. Reason: Too much', RequestEventType::ProposalDeclined->summary('Dana', 'Too much', RequestStatus::Reviewing));
        $this->assertSame('Dana declined the proposal, so this moved back to Reviewing', RequestEventType::ProposalDeclined->summary('Dana', null, RequestStatus::Reviewing));
        $this->assertSame('Dana declined the proposal', RequestEventType::ProposalDeclined->summary('Dana', '', null));
        $this->assertSame('Sam withdrew the proposal: SSO build, so this moved back to Reviewing', RequestEventType::ProposalWithdrawn->summary('Sam', 'SSO build', RequestStatus::Reviewing));
        $this->assertSame('Sam withdrew the proposal', RequestEventType::ProposalWithdrawn->summary('Sam', null, null));
        $this->assertSame('Sam withdrew the draft proposal: SSO build', RequestEventType::ProposalDiscarded->summary('Sam', 'SSO build', null));
        $this->assertSame('The proposal expired: SSO build, so this moved back to Reviewing', RequestEventType::ProposalExpired->summary('Synthetic Workspace', 'SSO build', RequestStatus::Reviewing));
        $this->assertSame('The proposal expired', RequestEventType::ProposalExpired->summary('Synthetic Workspace', null, null));
    }

    public function test_the_prefill_carries_what_was_asked_when_by_and_for_roughly_what(): void
    {
        $request = $this->request(['title' => 'SSO for the partner portal', 'body' => "  Partners sign in with their own provider.\n", 'number' => 7]);
        $this->assertSame([
            'title' => 'SSO for the partner portal',
            'summary' => "Partners sign in with their own provider.\n\nFrom request REQ-0007.",
        ], RequestProposals::prefill($request));

        $request = $this->request(['title' => 'Audit', 'body' => 'Check the logs.', 'number' => 12, 'needed_by' => '2027-02-01', 'budget_band' => RequestBudgetBand::From1kTo5k]);
        $this->assertSame("Check the logs.\n\nNeeded by: Feb 1, 2027\nBudget: \$1,000 – \$5,000\nFrom request REQ-0012.", RequestProposals::prefill($request)['summary']);

        // An empty body leaves no blank paragraph; a long one stops at the summary's limit.
        $this->assertSame('From request REQ-0001.', RequestProposals::prefill($this->request(['title' => 'x', 'body' => '   ', 'number' => 1]))['summary']);
        $long = RequestProposals::prefill($this->request(['title' => 'x', 'body' => str_repeat('é', RequestProposals::SUMMARY_MAX + 5), 'number' => 1]))['summary'];
        $this->assertSame(RequestProposals::SUMMARY_MAX, mb_strlen($long));
        $this->assertSame(str_repeat('é', RequestProposals::SUMMARY_MAX), $long);
    }

    public function test_the_billing_summary_prices_each_cadence_in_cadence_order(): void
    {
        $proposal = new ClientProposal;
        $proposal->setRelation('items', new Collection([
            $this->item('1', 50000, 'monthly'),
            $this->item('1.5', 1000, 'one_time'),
            $this->item('2', 2500, 'monthly'),
            $this->item('1', 300, 'annual'),
            $this->item('1', 700, 'not-a-cadence'),
        ]));

        $this->assertSame([
            ['label' => 'Monthly', 'amount' => 55000],
            ['label' => 'Yearly', 'amount' => 300],
            ['label' => 'Fixed fee', 'amount' => 2200],
        ], RequestProposals::billing($proposal));
        // The proposal's own items are left as they were.
        $this->assertCount(5, $proposal->items);
        $this->assertSame([], RequestProposals::billing((new ClientProposal)->setRelation('items', new Collection)));
    }

    public function test_an_item_without_a_cadence_is_a_fixed_fee_read_without_a_deprecation(): void
    {
        $proposal = new ClientProposal;
        // As an item made before its cadence was set reads; the column's default is a one-time charge too.
        $item = $this->item('2', 1500, 'monthly')->forceFill(['cadence' => null]);
        $proposal->setRelation('items', new Collection([$item]));

        // A null handed to the enum lookup is a deprecation, not a value: fail on it.
        set_error_handler(static function (int $level, string $message): never {
            throw new ErrorException($message, 0, $level);
        });
        try {
            $this->assertSame([['label' => 'Fixed fee', 'amount' => 3000]], RequestProposals::billing($proposal));
        } finally {
            restore_error_handler();
        }
    }

    public function test_every_cadence_has_a_label(): void
    {
        $labels = [];
        foreach (ChargeCadence::cases() as $cadence) {
            $labels[$cadence->value] = RequestProposals::cadenceLabel($cadence);
        }
        $this->assertSame(['monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'semi_annual' => 'Every six months', 'annual' => 'Yearly', 'one_time' => 'Fixed fee'], $labels);
    }

    public function test_the_preferred_agreement_is_the_projects_own_then_the_running_then_the_latest(): void
    {
        $companyWide = $this->agreement(['id' => 1, 'client_project_id' => null, 'status' => 'active', 'starts_on' => '2026-01-01']);
        $own = $this->agreement(['id' => 2, 'client_project_id' => 5, 'status' => 'active', 'starts_on' => '2025-01-01']);
        $other = $this->agreement(['id' => 3, 'client_project_id' => 6, 'status' => 'active', 'starts_on' => '2026-02-01']);
        $this->assertSame($own, AgreementBillingRateResolver::preferred([$companyWide, $own, $other], 5));
        $this->assertSame($companyWide, AgreementBillingRateResolver::preferred([$companyWide, $own, $other], 7));
        $this->assertSame($companyWide, AgreementBillingRateResolver::preferred(new Collection([$own, $companyWide]), null));
        $this->assertNull(AgreementBillingRateResolver::preferred([$own, $other], 7));
        $this->assertNull(AgreementBillingRateResolver::preferred([], 5));

        $ended = $this->agreement(['id' => 4, 'client_project_id' => 5, 'status' => 'expired', 'starts_on' => '2026-03-01']);
        $this->assertSame($own, AgreementBillingRateResolver::preferred([$ended, $own], 5));
        $renewal = $this->agreement(['id' => 5, 'client_project_id' => 5, 'status' => 'active', 'starts_on' => '2026-01-01']);
        $this->assertSame($renewal, AgreementBillingRateResolver::preferred([$own, $renewal], 5));
        $twin = $this->agreement(['id' => 6, 'client_project_id' => 5, 'status' => 'active', 'starts_on' => '2026-01-01']);
        $this->assertSame($twin, AgreementBillingRateResolver::preferred([$twin, $renewal], 5));
        $this->assertSame($twin, AgreementBillingRateResolver::preferred([$renewal, $twin], 5));
    }

    public function test_the_preferred_agreement_does_not_depend_on_the_order_it_was_loaded_in(): void
    {
        // Three candidates are enough for a comparator that answers "equal" where it means "first" to
        // let a sort leave the loser on top; two are always compared both ways round.
        $own = $this->agreement(['id' => 1, 'client_project_id' => 5, 'status' => 'active', 'starts_on' => '2025-01-01']);
        $wide = $this->agreement(['id' => 2, 'client_project_id' => null, 'status' => 'active', 'starts_on' => '2026-01-01']);
        $widerLater = $this->agreement(['id' => 3, 'client_project_id' => null, 'status' => 'active', 'starts_on' => '2026-02-01']);
        $ended = $this->agreement(['id' => 4, 'client_project_id' => 5, 'status' => 'expired', 'starts_on' => '2026-01-01']);
        $endedLater = $this->agreement(['id' => 5, 'client_project_id' => 5, 'status' => 'terminated', 'starts_on' => '2026-02-01']);
        foreach ([[$own, $wide, $widerLater], [$own, $ended, $endedLater]] as $agreements) {
            foreach ([[0, 1, 2], [0, 2, 1], [1, 0, 2], [1, 2, 0], [2, 0, 1], [2, 1, 0]] as $order) {
                $loaded = array_map(static fn (int $index): ClientAgreement => $agreements[$index], $order);
                $this->assertSame($own, AgreementBillingRateResolver::preferred($loaded, 5), implode(',', $order));
            }
        }
    }

    public function test_the_preferred_agreement_reads_any_iterable_and_a_project_key_however_it_was_typed(): void
    {
        $own = $this->agreement(['id' => 1, 'client_project_id' => 5, 'status' => 'active', 'starts_on' => '2025-01-01']);
        $wide = $this->agreement(['id' => 2, 'client_project_id' => null, 'status' => 'active', 'starts_on' => '2026-01-01']);

        // A generator may repeat a key; every agreement it yields is still a candidate.
        $repeating = (static function () use ($own, $wide): Generator {
            yield 'agreement' => $own;
            yield 'agreement' => $wide;
        })();
        $this->assertSame($own, AgreementBillingRateResolver::preferred($repeating, 5));

        // A driver that hands foreign keys back as strings still scopes the agreement to its project.
        $stringKeyed = $this->agreement(['id' => 3, 'client_project_id' => '5', 'status' => 'active', 'starts_on' => '2025-01-01']);
        $this->assertSame($stringKeyed, AgreementBillingRateResolver::preferred([$stringKeyed], 5));
        $this->assertNull(AgreementBillingRateResolver::preferred([$stringKeyed], 6));
        // And ranks it above a later company-wide agreement, as an int key would.
        $this->assertSame($stringKeyed, AgreementBillingRateResolver::preferred([$wide, $stringKeyed], 5));
        $this->assertSame($stringKeyed, AgreementBillingRateResolver::preferred([$stringKeyed, $wide], 5));
        // With no project, only company-wide agreements qualify.
        $this->assertSame($wide, AgreementBillingRateResolver::preferred([$own, $wide], null));
    }

    /** @param array<string, mixed> $attributes */
    private function agreement(array $attributes): ClientAgreement
    {
        $agreement = new ClientAgreement;
        $agreement->forceFill(['title' => 'Synthetic agreement', 'currency' => 'USD', 'status' => 'active', 'starts_on' => '2026-01-01', ...$attributes]);

        return $agreement;
    }

    /** @param array<string, mixed> $attributes */
    private function request(array $attributes): ClientRequest
    {
        $request = new ClientRequest;
        $request->forceFill($attributes);

        return $request;
    }

    private function item(string $quantity, int $unit, string $cadence): ClientProposalItem
    {
        $item = new ClientProposalItem;
        $item->forceFill(['description' => 'Synthetic line', 'quantity' => $quantity, 'unit_amount' => $unit, 'cadence' => $cadence]);

        return $item;
    }

    private function month(float $unused, float $rollover, float $negative, float $available): MonthSummary
    {
        return new MonthSummary(
            new OpeningBalance(10.0, $available - 10.0, 0.0, $available, 0.0, 0.0, 10.0, 0.0),
            new ClosingBalance(0.0, 0.0, $unused, 0.0, $negative, $rollover),
            0.0,
            '2026-03',
            10.0,
        );
    }
}
