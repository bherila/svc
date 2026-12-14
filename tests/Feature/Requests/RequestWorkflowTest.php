<?php

namespace Tests\Feature\Requests;

use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\ClientRequestEvent;
use App\Services\Requests\RequestActor;
use App\Services\Requests\RequestAssignment;
use App\Services\Requests\RequestDetails;
use App\Services\Requests\RequestWorkflow;
use App\Support\Requests\RequestEventType;
use App\Support\Requests\RequestKind;
use App\Support\Requests\RequestPriority;
use App\Support\Requests\RequestStatus;
use App\Support\Requests\RequestTransition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsClientRequests;
use Tests\TestCase;

final class RequestWorkflowTest extends TestCase
{
    use BuildsClientRequests;
    use RefreshDatabase;

    public function test_submission_numbers_each_workspace_in_its_own_sequence_and_records_the_event(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('numbering');
        [, , $otherCompany] = $this->requestWorld('numbering-other');
        $contact = $this->requestContact($company);

        $first = $this->submitRequest($company, $contact);
        $second = $this->submitRequest($company, $owner, client: false);
        $elsewhere = $this->submitRequest($otherCompany, $owner, client: false);

        $this->assertSame([1, 2, 1], [$first->number, $second->number, $elsewhere->number]);
        $this->assertSame('REQ-0001', $first->reference());
        $this->assertSame(RequestStatus::Submitted, $first->refresh()->status);
        $this->assertSame($contact->name, $first->requested_by_name);
        $this->assertSame(3, (int) DB::table('client_request_counters')->where('workspace_id', $workspace->id)->value('next_number'));

        $event = ClientRequestEvent::query()->where('workspace_id', $workspace->id)->where('client_request_id', $first->id)->sole();
        $this->assertSame(RequestEventType::Submitted, $event->type);
        $this->assertSame('client', $event->actor_side->value);
        $this->assertSame('workspace', ClientRequestEvent::query()->where('client_request_id', $second->id)->sole()->actor_side->value);
    }

    public function test_a_counter_behind_its_rows_never_reuses_a_number(): void
    {
        [$workspace, $owner, $company] = $this->requestWorld('counter-behind');
        $this->submitRequest($company, $owner, client: false);
        $this->submitRequest($company, $owner, client: false);
        DB::table('client_request_counters')->where('workspace_id', $workspace->id)->update(['next_number' => 1]);

        $this->assertSame(3, $this->submitRequest($company, $owner, client: false)->number);
    }

    public function test_the_lifecycle_runs_through_the_table_and_stamps_each_moment(): void
    {
        [, $owner, $company] = $this->requestWorld('lifecycle');
        $contact = $this->requestContact($company);
        $request = $this->submitRequest($company, $contact);

        foreach ([RequestTransition::Review, RequestTransition::Approve, RequestTransition::Start, RequestTransition::Deliver, RequestTransition::Close] as $transition) {
            $request = $this->moveRequest($request, $owner, $transition);
            $this->assertSame($transition->target(), $request->refresh()->status);
        }

        $this->assertNotNull($request->reviewed_at);
        $this->assertNotNull($request->approved_at);
        $this->assertNotNull($request->started_at);
        $this->assertNotNull($request->delivered_at);
        $this->assertNotNull($request->closed_at);
        $this->assertSame(6, ClientRequestEvent::query()->where('client_request_id', $request->id)->count());

        $request = $this->moveRequest($request, $owner, RequestTransition::Reopen);
        $this->assertSame(RequestStatus::Reviewing, $request->refresh()->status);
        $this->assertNull($request->closed_at);
    }

    public function test_a_stale_version_is_refused_and_changes_nothing(): void
    {
        [, $owner, $company] = $this->requestWorld('stale');
        $request = $this->submitRequest($company, $owner, client: false);
        $seen = $request->lock_version;
        $this->moveRequest($request, $owner, RequestTransition::Review);

        $this->assertRefused('version', fn () => app(RequestWorkflow::class)->transition($request, RequestActor::workspace($owner), RequestTransition::Approve, $seen, null));
        $this->assertSame(RequestStatus::Reviewing, $request->refresh()->status);

        $details = new RequestDetails(RequestKind::Change, 'Changed title', 'Changed body', RequestPriority::Urgent, null, null, null);
        $this->assertRefused('version', fn () => app(RequestWorkflow::class)->update($request, RequestActor::workspace($owner), $seen, $details, RequestAssignment::unchanged()));
        $this->assertSame('SSO for the partner portal', $request->refresh()->title);
    }

    public function test_each_side_takes_only_its_own_transitions_and_only_from_the_statuses_the_table_allows(): void
    {
        [, $owner, $company] = $this->requestWorld('sides');
        $contact = $this->requestContact($company);
        $request = $this->submitRequest($company, $contact);
        $workflow = app(RequestWorkflow::class);

        $this->assertRefused('transition', fn () => $workflow->transition($request, RequestActor::client($contact), RequestTransition::Approve, $request->lock_version, null));
        $this->assertRefused('transition', fn () => $workflow->transition($request, RequestActor::workspace($owner), RequestTransition::Withdraw, $request->lock_version, null));
        $this->assertRefused('transition', fn () => $workflow->transition($request, RequestActor::workspace($owner), RequestTransition::Deliver, $request->lock_version, null));
        $this->assertSame(RequestStatus::Submitted, $request->refresh()->status);

        $this->moveRequest($request, $contact, RequestTransition::Withdraw);
        $this->assertSame(RequestStatus::Withdrawn, $request->refresh()->status);
        $this->assertRefused('transition', fn () => $workflow->transition($request, RequestActor::client($contact), RequestTransition::Withdraw, $request->lock_version, null));
    }

    public function test_ask_and_decline_need_a_message_and_use_it_where_the_client_reads_it(): void
    {
        [, $owner, $company] = $this->requestWorld('messages');
        $request = $this->submitRequest($company, $this->requestContact($company));
        $workflow = app(RequestWorkflow::class);

        $this->assertRefused('message', fn () => $workflow->transition($request, RequestActor::workspace($owner), RequestTransition::Ask, $request->lock_version, '   '));
        $this->assertRefused('message', fn () => $workflow->transition($request, RequestActor::workspace($owner), RequestTransition::Decline, $request->lock_version, null));

        $this->moveRequest($request, $owner, RequestTransition::Ask, 'Do partners without an identity provider keep passwords?');
        $request->refresh();
        $this->assertSame(RequestStatus::NeedsInfo, $request->status);
        $this->assertNotNull($request->reviewed_at);
        $question = ClientRequestComment::query()->where('client_request_id', $request->id)->sole();
        $this->assertFalse($question->is_internal);
        $this->assertSame('Do partners without an identity provider keep passwords?', $question->body);

        $this->moveRequest($request, $owner, RequestTransition::Decline, 'Out of scope for this engagement.');
        $request->refresh();
        $this->assertSame(RequestStatus::Declined, $request->status);
        $this->assertSame('Out of scope for this engagement.', $request->decline_reason);
        $this->assertSame(1, ClientRequestComment::query()->where('client_request_id', $request->id)->count(), 'The reason is kept on the request, not posted twice.');

        $this->moveRequest($request, $owner, RequestTransition::Reopen);
        $this->assertNull($request->refresh()->decline_reason);
    }

    public function test_a_client_reply_to_needs_info_returns_the_request_to_review_with_an_event(): void
    {
        [, $owner, $company] = $this->requestWorld('auto-return');
        $contact = $this->requestContact($company);
        $request = $this->submitRequest($company, $contact);
        $this->moveRequest($request, $owner, RequestTransition::Ask, 'Which identity providers?');
        $workflow = app(RequestWorkflow::class);

        // The team's own note does not answer the question.
        $workflow->comment($request, RequestActor::workspace($owner), 'Chasing them tomorrow.', true);
        $this->assertSame(RequestStatus::NeedsInfo, $request->refresh()->status);

        $workflow->comment($request, RequestActor::client($contact), 'Microsoft Entra and Okta.', false);
        $this->assertSame(RequestStatus::Reviewing, $request->refresh()->status);
        $returned = ClientRequestEvent::query()->where('client_request_id', $request->id)->where('type', RequestEventType::Returned->value)->sole();
        $this->assertSame(RequestStatus::NeedsInfo, $returned->from_status);
        $this->assertSame(RequestStatus::Reviewing, $returned->to_status);
        $this->assertSame($contact->name, $returned->actor_name);

        // Replying again while reviewing changes nothing.
        $workflow->comment($request, RequestActor::client($contact), 'Also Google Workspace.', false);
        $this->assertSame(RequestStatus::Reviewing, $request->refresh()->status);
        $this->assertSame(1, ClientRequestEvent::query()->where('client_request_id', $request->id)->where('type', RequestEventType::Returned->value)->count());
    }

    public function test_only_the_team_writes_internal_notes_and_a_client_cannot_reply_to_a_finished_request(): void
    {
        [, $owner, $company] = $this->requestWorld('internal');
        $contact = $this->requestContact($company);
        $request = $this->submitRequest($company, $contact);
        $workflow = app(RequestWorkflow::class);

        $this->assertRefused('internal', fn () => $workflow->comment($request, RequestActor::client($contact), 'Secret?', true));
        $this->assertRefused('body', fn () => $workflow->comment($request, RequestActor::client($contact), '   ', false));
        $note = $workflow->comment($request, RequestActor::workspace($owner), 'Budget looks thin.', true);
        $this->assertTrue($note->is_internal);

        $this->moveRequest($request, $contact, RequestTransition::Withdraw);
        $this->assertRefused('body', fn () => $workflow->comment($request, RequestActor::client($contact), 'Actually, wait.', false));
        $workflow->comment($request, RequestActor::workspace($owner), 'Noted the withdrawal.', false);
        $this->assertSame(2, ClientRequestComment::query()->where('client_request_id', $request->id)->count());
    }

    public function test_an_edit_records_what_changed_and_a_finished_request_cannot_be_edited(): void
    {
        [$workspace, $owner, $company, $project] = $this->requestWorld('edit');
        $request = $this->submitRequest($company, $owner, client: false);
        $workflow = app(RequestWorkflow::class);
        $details = new RequestDetails(RequestKind::Change, 'Partner SSO', 'Rewritten', RequestPriority::Urgent, $project, null, null);
        $member = $this->requestMember($workspace, $project, 'manager', 'edit-assignee');

        $workflow->update($request, RequestActor::workspace($owner), $request->lock_version, $details, RequestAssignment::to($member));
        $request->refresh();
        $this->assertSame('Partner SSO', $request->title);
        $this->assertSame($project->id, $request->client_project_id);
        $this->assertSame($member->id, $request->assignee_user_id);
        $types = ClientRequestEvent::query()->where('client_request_id', $request->id)->orderBy('id')->pluck('type')->map(fn (RequestEventType $type): string => $type->value)->all();
        $this->assertSame(['submitted', 'updated', 'assigned'], $types);

        // Nothing changed: no new version, no event.
        $version = $request->lock_version;
        $workflow->update($request, RequestActor::workspace($owner), $version, $details, RequestAssignment::unchanged());
        $this->assertSame($version, $request->refresh()->lock_version);

        $this->assertRefused('request', fn () => $workflow->update($request, RequestActor::client($owner), $version, $details, RequestAssignment::unchanged()));

        $this->moveRequest($request, $owner, RequestTransition::Decline, 'No.');
        $request->refresh();
        $this->assertRefused('request', fn () => $workflow->update($request, RequestActor::workspace($owner), $request->lock_version, $details, RequestAssignment::to(null)));
    }

    public function test_a_project_of_another_client_is_refused(): void
    {
        [, $owner, $company] = $this->requestWorld('foreign-project');
        [, , , $foreignProject] = $this->requestWorld('foreign-project-other');

        $this->assertRefused('project', fn () => app(RequestWorkflow::class)->submit($company, RequestActor::workspace($owner),
            new RequestDetails(RequestKind::Question, 'Question', 'Body', RequestPriority::Low, $foreignProject, null, null)));
        $this->assertSame(0, ClientRequest::query()->count());
    }

    public function test_events_are_append_only(): void
    {
        [, $owner, $company] = $this->requestWorld('append-only');
        $request = $this->submitRequest($company, $owner, client: false);
        $event = ClientRequestEvent::query()->where('client_request_id', $request->id)->sole();

        $this->expectException(\LogicException::class);
        $event->forceFill(['actor_name' => 'Someone else'])->save();
    }

    private function assertRefused(string $field, callable $act): void
    {
        try {
            $act();
            $this->fail('Expected a refusal on '.$field);
        } catch (ValidationException $refusal) {
            $this->assertArrayHasKey($field, $refusal->errors());
        }
    }
}
