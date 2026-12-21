<?php

namespace Tests\Unit\Engagement;

use App\Models\ClientProposal;
use App\Models\ClientRequest;
use App\Models\Workspace;
use App\Services\Engagement\ProposalExpiry;
use App\Services\Requests\RequestStanding;
use App\Support\Engagement\ProposalStatus;
use App\Support\Requests\RequestStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Processors\Processor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

/**
 * How a proposal stands on a day, and so how the request waiting on it does,
 * without the database: the offer runs through its valid-until day, in the
 * workspace's own calendar.
 */
#[CoversClass(ProposalStatus::class)]
#[CoversClass(ProposalExpiry::class)]
#[CoversClass(ClientProposal::class)]
#[CoversClass(RequestStanding::class)]
final class ProposalStandingTest extends TestCase
{
    public function test_only_a_sent_proposal_expires_and_only_after_its_last_day(): void
    {
        $this->assertSame(ProposalStatus::Sent, ProposalStatus::Sent->asOf('2027-03-20', '2027-03-19'));
        $this->assertSame(ProposalStatus::Sent, ProposalStatus::Sent->asOf('2027-03-20', '2027-03-20'));
        $this->assertSame(ProposalStatus::Expired, ProposalStatus::Sent->asOf('2027-03-20', '2027-03-21'));
        $this->assertSame(ProposalStatus::Sent, ProposalStatus::Sent->asOf(null, '2027-03-21'));
        foreach (ProposalStatus::cases() as $status) {
            if ($status !== ProposalStatus::Sent) {
                $this->assertSame($status, $status->asOf('2027-03-20', '2027-03-21'));
            }
        }
    }

    public function test_what_each_status_allows(): void
    {
        $outstanding = [];
        foreach (ProposalStatus::cases() as $status) {
            $outstanding[$status->value] = $status->isOutstanding();
        }
        $this->assertSame(['draft' => true, 'sent' => true, 'accepted' => false, 'declined' => false, 'expired' => false, 'withdrawn' => false], $outstanding);
        // A client never reads a draft, nor one taken back.
        $this->assertTrue(ProposalStatus::Declined->isClientReadable());
        $this->assertFalse(ProposalStatus::Withdrawn->isClientReadable());
        $this->assertSame(['sent', 'accepted', 'declined', 'expired'], ProposalStatus::clientReadableValues());
        $this->assertSame(['draft', 'sent', 'accepted', 'declined', 'expired', 'withdrawn'], ProposalStatus::values());
    }

    public function test_expiry_is_judged_on_the_workspaces_day_and_only_while_unsettled(): void
    {
        $this->travelTo(Carbon::parse('2027-03-21 03:00:00'));
        $expiry = new ProposalExpiry;

        $west = $this->proposal('sent', '2027-03-20', 'America/Los_Angeles');
        $this->assertSame(ProposalStatus::Sent, $expiry->standing($west));
        $this->assertFalse($expiry->pastValidity($west));
        $this->assertFalse($expiry->isUnsettled($west));

        $utc = $this->proposal('sent', '2027-03-20', 'UTC');
        $this->assertSame(ProposalStatus::Expired, $expiry->standing($utc));
        $this->assertTrue($expiry->pastValidity($utc));
        $this->assertTrue($expiry->isUnsettled($utc));

        // A draft may be past its day and is not expired; a stored expiry is settled already.
        $draft = $this->proposal('draft', '2027-03-20', 'UTC');
        $this->assertTrue($expiry->pastValidity($draft));
        $this->assertFalse($expiry->isUnsettled($draft));
        $this->assertFalse($expiry->settle($draft));
        $this->assertSame('draft', $draft->status);
        $this->assertFalse($expiry->isUnsettled($this->proposal('expired', '2027-03-20', 'UTC')));
        $this->assertFalse($expiry->pastValidity($this->proposal('sent', null, 'UTC')));
    }

    public function test_the_query_finds_what_the_reader_shows(): void
    {
        $sql = static fn (ProposalStatus $status): string => str_replace(['"', '`'], '', ClientProposal::query()->whereStanding($status, CarbonImmutable::parse('2027-03-21'))->toRawSql());
        $from = 'select * from client_proposals where ';

        $this->assertSame($from."client_proposals.status = 'sent' and (client_proposals.valid_until is null or client_proposals.valid_until >= '2027-03-21')", $sql(ProposalStatus::Sent));
        $this->assertSame($from."(client_proposals.status = 'expired' or (client_proposals.status = 'sent' and client_proposals.valid_until < '2027-03-21'))", $sql(ProposalStatus::Expired));
        foreach ([ProposalStatus::Draft, ProposalStatus::Accepted, ProposalStatus::Declined, ProposalStatus::Withdrawn] as $status) {
            $this->assertSame($from."client_proposals.status = '{$status->value}'", $sql($status));
        }
    }

    public function test_a_request_filter_asks_about_the_proposal_only_when_it_tells_the_two_statuses_apart(): void
    {
        $this->travelTo(Carbon::parse('2027-03-21 03:00:00'));
        $workspace = (new Workspace)->forceFill(['id' => 7, 'timezone' => 'UTC']);
        $sql = static fn (RequestStatus ...$statuses): string => str_replace(['"', '`'], '', (new RequestStanding)->whereStatusIn(ClientRequest::query(), array_values($statuses), $workspace)->toRawSql());
        $from = 'select * from client_requests where ';
        $lapsed = "client_requests.status = 'proposal_sent' and exists (select * from client_proposals where client_requests.client_proposal_id = client_proposals.id and client_proposals.workspace_id = 7"
            ." and (client_proposals.status = 'expired' or (client_proposals.status = 'sent' and client_proposals.valid_until < '2027-03-21')))";

        $this->assertSame($from."client_requests.status in ('closed')", $sql(RequestStatus::Closed));
        $this->assertSame($from."client_requests.status in ('reviewing', 'proposal_sent')", $sql(RequestStatus::Reviewing, RequestStatus::ProposalSent));
        $this->assertSame($from."(client_requests.status in ('submitted', 'reviewing') or ({$lapsed}))", $sql(RequestStatus::Submitted, RequestStatus::Reviewing));
        $this->assertSame($from."client_requests.status in ('needs_info', 'proposal_sent') and not ({$lapsed})", $sql(RequestStatus::NeedsInfo, RequestStatus::ProposalSent));
    }

    public function test_requests_waiting_on_no_proposal_are_left_alone_without_a_query(): void
    {
        $reviewing = new ClientRequest;
        $reviewing->setRawAttributes(['status' => 'reviewing', 'client_proposal_id' => 3], true);
        $unlinked = new ClientRequest;
        $unlinked->setRawAttributes(['status' => 'proposal_sent', 'client_proposal_id' => null], true);
        DB::enableQueryLog();

        (new RequestStanding)->apply([$reviewing, $unlinked], (new Workspace)->forceFill(['id' => 7, 'timezone' => 'UTC']));

        $this->assertSame([], DB::getQueryLog());
        $this->assertSame([RequestStatus::Reviewing, RequestStatus::ProposalSent], [$reviewing->status, $unlinked->status]);
    }

    public function test_requests_waiting_on_a_proposal_are_looked_up_together_by_their_own_proposals(): void
    {
        $this->travelTo(Carbon::parse('2027-03-21 03:00:00'));
        $requests = [];
        foreach ([['proposal_sent', 3], ['proposal_sent', 5], ['reviewing', 8]] as [$status, $proposal]) {
            $requests[] = (new ClientRequest)->setRawAttributes(['status' => $status, 'client_proposal_id' => $proposal], true);
        }

        // Pretending answers every query with nothing, so no database is asked.
        $queries = DB::pretend(static fn () => (new RequestStanding)->apply($requests, (new Workspace)->forceFill(['id' => 7, 'timezone' => 'UTC'])));

        $this->assertCount(1, $queries);
        $this->assertStringEndsWith('client_proposals.id in (3, 5)', str_replace(['"', '`'], '', $queries[0]['query']));
        $this->assertSame([RequestStatus::ProposalSent, RequestStatus::ProposalSent, RequestStatus::Reviewing], array_column($requests, 'status'));
    }

    public function test_only_the_requests_whose_own_proposal_has_lapsed_are_shown_back_in_review(): void
    {
        $lapsed = (new ClientRequest)->setRawAttributes(['status' => 'proposal_sent', 'client_proposal_id' => 3], true);
        $open = (new ClientRequest)->setRawAttributes(['status' => 'proposal_sent', 'client_proposal_id' => 5], true);
        // Stands in for the database, which finds that proposal 3 has lapsed.
        DB::connection()->setPostProcessor(new class extends Processor
        {
            /**
             * @param  array<mixed>  $results
             * @return list<object>
             */
            public function processSelect(Builder $query, $results): array
            {
                return [(object) ['id' => 3]];
            }
        });

        DB::pretend(static fn () => (new RequestStanding)->apply([$lapsed, $open], (new Workspace)->forceFill(['id' => 7, 'timezone' => 'UTC'])));

        $this->assertSame([RequestStatus::Reviewing, RequestStatus::ProposalSent], [$lapsed->status, $open->status]);
        // Shown so, never written.
        $this->assertFalse($lapsed->isDirty());
    }

    private function proposal(string $status, ?string $validUntil, string $timezone): ClientProposal
    {
        $proposal = new ClientProposal(['status' => $status, 'valid_until' => $validUntil, 'title' => 'Synthetic proposal', 'currency' => 'USD']);

        return $proposal->setRelation('workspace', (new Workspace)->forceFill(['timezone' => $timezone]));
    }
}
