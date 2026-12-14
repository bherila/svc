<?php

namespace App\Services\Requests;

use App\Models\ClientCompany;
use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\ClientRequestEvent;
use App\Support\Concurrency\Locks;
use App\Support\Requests\RequestEventType;
use App\Support\Requests\RequestSide;
use App\Support\Requests\RequestStatus;
use App\Support\Requests\RequestTransition;
use App\Support\WorkspaceClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of client requests (docs/client-requests.md, "Lifecycle").
 *
 * One public method per verb. Each runs in one transaction, locks the request
 * row before deciding anything, checks the caller's `lock_version` where the
 * caller is acting on what they last saw, refuses a move the transition table
 * does not allow for the actor's side, and records what happened as a
 * `ClientRequestEvent` in the same transaction.
 *
 * Authorization is the caller's: by the time a method here runs, the actor has
 * been shown to reach the request through the route family that built the
 * `RequestActor`. What is checked here is what the actor's *side* may do,
 * because that is a property of the request's lifecycle rather than of who the
 * person is.
 *
 * Nothing here is deferred or queued: there is no notification in this slice,
 * and every write happens in the request.
 */
final class RequestWorkflow
{
    private const string COUNTERS = 'client_request_counters';

    public function __construct(private readonly WorkspaceClock $clock = new WorkspaceClock) {}

    /** A new request for the company, numbered in its workspace's sequence. */
    public function submit(ClientCompany $company, RequestActor $actor, RequestDetails $details): ClientRequest
    {
        $this->assertProjectBelongs($company->workspace_id, $company->id, $details);

        return DB::transaction(function () use ($company, $actor, $details): ClientRequest {
            $now = $this->clock->instant();
            $number = $this->allocateNumber((int) $company->workspace_id);

            $request = ClientRequest::query()->create([
                ...$details->attributes(),
                'workspace_id' => $company->workspace_id,
                'client_company_id' => $company->id,
                'number' => $number,
                'status' => RequestStatus::Submitted->value,
                'requested_by_user_id' => $actor->user->id,
                'requested_by_name' => $actor->name(),
                'submitted_at' => $now,
            ]);

            $this->record($request, $actor, RequestEventType::Submitted, null, RequestStatus::Submitted);

            return $request;
        });
    }

    /**
     * An operator's edit of the details and assignee. Only for an open
     * request, and only against the version the operator last saw.
     */
    public function update(ClientRequest $request, RequestActor $actor, int $version, RequestDetails $details, RequestAssignment $assignment): ClientRequest
    {
        if ($actor->side !== RequestSide::Workspace) {
            throw ValidationException::withMessages(['request' => 'Only the team working on a request can edit it.']);
        }
        $this->assertProjectBelongs($request->workspace_id, $request->client_company_id, $details);

        return DB::transaction(function () use ($request, $actor, $version, $details, $assignment): ClientRequest {
            $locked = $this->lock($request, $version);

            if ($locked->status->isFinished()) {
                throw ValidationException::withMessages(['request' => 'A finished request cannot be edited. Reopen it first.']);
            }

            $locked->fill($details->attributes());
            $changedDetails = $locked->isDirty();

            $assigneeChanged = $assignment->changes && $locked->assignee_user_id !== $assignment->assignee?->id;
            if ($assigneeChanged) {
                $locked->assignee_user_id = $assignment->assignee?->id;
            }

            if (! $changedDetails && ! $assigneeChanged) {
                return $locked;
            }

            $locked->save();

            if ($changedDetails) {
                $this->record($locked, $actor, RequestEventType::Updated, null, null);
            }
            if ($assigneeChanged) {
                $assignment->assignee === null
                    ? $this->record($locked, $actor, RequestEventType::Unassigned, null, null)
                    : $this->record($locked, $actor, RequestEventType::Assigned, null, null, $assignment->assignee->name);
            }

            return $locked;
        });
    }

    /**
     * Move the request along one transition of the table. `ask` posts the
     * message as a comment the client answers; `decline` keeps it as the
     * reason the client reads; any other move posts a message, when given,
     * as an ordinary comment.
     */
    public function transition(ClientRequest $request, RequestActor $actor, RequestTransition $transition, int $version, ?string $message): ClientRequest
    {
        $message = self::normalisedMessage($message);

        if ($transition->side() !== $actor->side) {
            throw ValidationException::withMessages(['transition' => 'That action is not yours to take on this request.']);
        }
        if ($transition->requiresMessage() && $message === null) {
            throw ValidationException::withMessages(['message' => $transition === RequestTransition::Decline
                ? 'Say why, so the client knows.'
                : 'Write the question for the client.']);
        }

        return DB::transaction(function () use ($request, $actor, $transition, $version, $message): ClientRequest {
            $locked = $this->lock($request, $version);
            $from = $locked->status;

            if (! $transition->allowsFrom($from)) {
                throw ValidationException::withMessages(['transition' => sprintf(
                    '%s is not possible while the request is %s.',
                    $transition->label(),
                    strtolower($from->label()),
                )]);
            }

            $now = $this->clock->instant();
            $target = $transition->target();
            $locked->status = $target;

            match ($transition) {
                RequestTransition::Review, RequestTransition::Ask => $locked->reviewed_at ??= $now,
                RequestTransition::Approve => $locked->approved_at ??= $now,
                RequestTransition::Start => $locked->started_at ??= $now,
                RequestTransition::Deliver => $locked->delivered_at ??= $now,
                RequestTransition::Close, RequestTransition::Withdraw => $locked->closed_at = $now,
                RequestTransition::Decline => $locked->forceFill(['closed_at' => $now, 'decline_reason' => $message]),
                RequestTransition::Reopen => $locked->forceFill(['closed_at' => null, 'decline_reason' => null]),
            };
            if ($transition === RequestTransition::Approve) {
                $locked->reviewed_at ??= $now;
            }

            $locked->save();
            $this->record($locked, $actor, RequestEventType::Transitioned, $from, $target, $transition->value);

            if ($message !== null && $transition !== RequestTransition::Decline) {
                $this->postComment($locked, $actor, $message, false);
            }

            return $locked;
        });
    }

    /**
     * Add to the conversation. An internal note is the workspace's alone. A
     * client's reply to a request that was waiting for information returns it
     * to review, in the same transaction, and the event says so.
     */
    public function comment(ClientRequest $request, RequestActor $actor, string $body, bool $internal): ClientRequestComment
    {
        $body = trim($body);
        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Write a message first.']);
        }
        if ($internal && $actor->side !== RequestSide::Workspace) {
            throw ValidationException::withMessages(['internal' => 'Only the team can write internal notes.']);
        }

        return DB::transaction(function () use ($request, $actor, $body, $internal): ClientRequestComment {
            $locked = $this->lock($request, null);

            if ($actor->side === RequestSide::Client && $locked->status->isFinished()) {
                throw ValidationException::withMessages(['body' => 'This request is finished. Start a new request instead.']);
            }

            $comment = $this->postComment($locked, $actor, $body, $internal);

            if ($actor->side === RequestSide::Client && $locked->status === RequestStatus::NeedsInfo) {
                $locked->status = RequestStatus::Reviewing;
                $locked->save();
                $this->record($locked, $actor, RequestEventType::Returned, RequestStatus::NeedsInfo, RequestStatus::Reviewing);
            }

            return $comment;
        });
    }

    /**
     * Lock the request and, when the caller acted on a version, refuse an
     * older one. The row is re-read under the lock, so every decision after
     * this sees what is committed, never the transaction's snapshot.
     */
    private function lock(ClientRequest $request, ?int $version): ClientRequest
    {
        $locked = ClientRequest::query()
            ->where('workspace_id', $request->workspace_id)
            ->where('client_company_id', $request->client_company_id)
            ->whereKey($request->getKey())
            ->tap(Locks::forUpdate())
            ->firstOrFail();

        if ($version !== null && $locked->lock_version !== $version) {
            throw ValidationException::withMessages(['version' => 'This request changed since you opened it. Reload it and try again.']);
        }

        return $locked;
    }

    /**
     * The next number in the workspace's sequence, under the counter row's
     * lock. Upserted rather than inserted-if-missing: InnoDB locks a duplicate
     * an upsert meets exclusively, where an ignored insert takes a shared lock
     * two submissions would each hold while waiting to upgrade it.
     */
    private function allocateNumber(int $workspaceId): int
    {
        $now = $this->clock->instant();
        DB::table(self::COUNTERS)->upsert([[
            'workspace_id' => $workspaceId,
            'next_number' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['workspace_id'], ['updated_at']);

        $next = (int) DB::table(self::COUNTERS)->where('workspace_id', $workspaceId)->tap(Locks::forUpdate())->value('next_number');

        // A counter behind the rows it numbers - restored from an older copy,
        // say - must not hand out a number already taken.
        $highest = (int) ClientRequest::query()->where('workspace_id', $workspaceId)->max('number');
        $number = max($next, $highest + 1);

        DB::table(self::COUNTERS)->where('workspace_id', $workspaceId)->update(['next_number' => $number + 1, 'updated_at' => $now]);

        return $number;
    }

    private function postComment(ClientRequest $request, RequestActor $actor, string $body, bool $internal): ClientRequestComment
    {
        return ClientRequestComment::query()->create([
            'workspace_id' => $request->workspace_id,
            'client_request_id' => $request->id,
            'body' => $body,
            'author_user_id' => $actor->user->id,
            'author_name' => $actor->name(),
            'author_side' => $actor->side->value,
            'is_internal' => $internal,
        ]);
    }

    private function record(ClientRequest $request, RequestActor $actor, RequestEventType $type, ?RequestStatus $from, ?RequestStatus $to, ?string $detail = null): void
    {
        ClientRequestEvent::query()->create([
            'workspace_id' => $request->workspace_id,
            'client_request_id' => $request->id,
            'type' => $type->value,
            'from_status' => $from?->value,
            'to_status' => $to?->value,
            'actor_user_id' => $actor->user->id,
            'actor_name' => $actor->name(),
            'actor_side' => $actor->side->value,
            'detail' => $detail === null ? null : mb_substr($detail, 0, 255),
            'is_internal' => $type->isInternal(),
        ]);
    }

    private function assertProjectBelongs(int $workspaceId, int $companyId, RequestDetails $details): void
    {
        $project = $details->project;
        if ($project !== null && ((int) $project->workspace_id !== $workspaceId || (int) $project->client_company_id !== $companyId)) {
            throw ValidationException::withMessages(['project' => 'Choose one of this client\'s projects.']);
        }
    }

    private static function normalisedMessage(?string $message): ?string
    {
        $message = $message === null ? null : trim($message);

        return $message === '' ? null : $message;
    }
}
