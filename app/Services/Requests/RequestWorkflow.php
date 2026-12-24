<?php

namespace App\Services\Requests;

use App\Models\ClientCompany;
use App\Models\ClientProposal;
use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\ClientRequestEvent;
use App\Models\User;
use App\Services\Engagement\ProposalExpiry;
use App\Support\Concurrency\Locks;
use App\Support\Engagement\ProposalStatus;
use App\Support\Requests\RequestEventType;
use App\Support\Requests\RequestSide;
use App\Support\Requests\RequestStatus;
use App\Support\Requests\RequestTransition;
use App\Support\WorkspaceClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
 * Every verb on an existing request also settles its proposal when the offer
 * has lapsed ({@see lock()}), so the verb acts on the request as readers
 * already see it ({@see RequestStanding}).
 *
 * Authorization is the caller's: by the time a method here runs, the actor has
 * been shown to reach the request through the route family that built the
 * `RequestActor`. What is checked here is what the actor's *side* may do,
 * because that is a property of the request's lifecycle rather than of who the
 * person is.
 *
 * Every write happens in the request, and nothing is queued. The one thing
 * deferred is email: {@see RequestNotifier} sends it once the change commits.
 */
final class RequestWorkflow
{
    private const string COUNTERS = 'client_request_counters';

    public function __construct(
        private readonly RequestNotifier $notifier,
        private readonly WorkspaceClock $clock = new WorkspaceClock,
        private readonly ProposalExpiry $expiry = new ProposalExpiry,
        private readonly RequestGrants $grants = new RequestGrants,
    ) {}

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
            $this->notifier->submitted($request, $actor);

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
            [$locked] = $this->lock($request, $version);

            if ($locked->status->isFinished()) {
                throw ValidationException::withMessages(['request' => 'A finished request cannot be edited. Reopen it first.']);
            }

            $locked->fill($details->attributes());
            $changedDetails = $locked->isDirty();
            $movedProject = $locked->isDirty('client_project_id');

            $assigneeChanged = $assignment->changes && $locked->assignee_user_id !== $assignment->assignee?->id;
            if ($assigneeChanged) {
                $locked->assignee_user_id = $assignment->assignee?->id;
            }

            if (! $changedDetails && ! $assigneeChanged) {
                return $locked;
            }

            $locked->save();

            // A subcontractor was given it under the project it has now left.
            if ($movedProject) {
                $this->grants->endForRequest($locked, $actor->user);
            }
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
            [$locked] = $this->lock($request, $version);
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
                $comment = $this->postComment($locked, $actor, $message, false);
                $this->notifier->commented($locked, $actor, $comment, $transition === RequestTransition::Ask);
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
        if ($internal && ($actor->side !== RequestSide::Workspace || $actor->participant !== null)) {
            throw ValidationException::withMessages(['internal' => 'Only the team can write internal notes.']);
        }

        return DB::transaction(function () use ($request, $actor, $body, $internal): ClientRequestComment {
            [$locked] = $this->lock($request, null);

            if ($actor->side === RequestSide::Client && $locked->status->isFinished()) {
                throw ValidationException::withMessages(['body' => 'This request is finished. Start a new request instead.']);
            }
            if ($actor->participant !== null && $locked->status->isFinished()) {
                throw ValidationException::withMessages(['body' => 'This request is finished, so its conversation is closed.']);
            }

            $comment = $this->postComment($locked, $actor, $body, $internal);

            if ($actor->side === RequestSide::Client && $locked->status === RequestStatus::NeedsInfo) {
                $locked->status = RequestStatus::Reviewing;
                $locked->save();
                $this->record($locked, $actor, RequestEventType::Returned, RequestStatus::NeedsInfo, RequestStatus::Reviewing);
            }
            $this->notifier->commented($locked, $actor, $comment, false);

            return $comment;
        });
    }

    /**
     * Start a proposal from the request (docs/client-requests.md, "Where the
     * work goes"): `$draft` writes the proposal, under the request's lock, and
     * the request links it as its current proposal. The request does not move:
     * it reaches `proposal_sent` when the proposal is sent, and `approved` when
     * it is accepted. One proposal is out at a time; one declined, withdrawn or
     * expired is replaced.
     *
     * @param  \Closure(ClientRequest): ClientProposal  $draft
     */
    public function draftProposal(ClientRequest $request, RequestActor $actor, int $version, \Closure $draft): ClientProposal
    {
        if ($actor->side !== RequestSide::Workspace) {
            throw ValidationException::withMessages(['request' => 'Only the team working on a request can propose for it.']);
        }

        return DB::transaction(function () use ($request, $actor, $version, $draft): ClientProposal {
            [$locked, $current] = $this->lock($request, $version);

            if ($locked->status->isFinished()) {
                throw ValidationException::withMessages(['request' => 'A finished request cannot be proposed for. Reopen it first.']);
            }
            // The link moved since the caller loaded the request, so what it names now is not what was locked.
            if ($locked->client_proposal_id !== null && $current === null) {
                throw self::stale();
            }
            if ($current !== null && ProposalStatus::from($current->status)->isOutstanding()) {
                throw ValidationException::withMessages(['proposal' => 'This request already has a proposal out. Withdraw it, or wait for the client to answer it, first.']);
            }

            $proposal = $draft($locked);
            if ((int) $proposal->workspace_id !== (int) $locked->workspace_id || (int) $proposal->client_company_id !== (int) $locked->client_company_id) {
                throw new \LogicException('A request\'s proposal is for the request\'s client.');
            }

            $locked->client_proposal_id = $proposal->id;
            $locked->save();
            $this->record($locked, $actor, RequestEventType::ProposalDrafted, null, null, $proposal->title);

            return $proposal;
        });
    }

    /**
     * The request a proposal answers, locked, or null for a proposal no
     * request links. Taken by every act on a proposal right after the
     * proposal's own lock and before anything later in the registry (the
     * company acceptance reaches), so the request is never locked out of order.
     */
    public function lockForProposal(ClientProposal $proposal): ?ClientRequest
    {
        return ClientRequest::query()
            ->where('workspace_id', $proposal->workspace_id)
            ->where('client_company_id', $proposal->client_company_id)
            ->where('client_proposal_id', $proposal->getKey())
            ->tap(Locks::forUpdate())
            ->first();
    }

    /**
     * The request's proposal went to the client, inside the transaction that
     * sent it, with the request already locked by {@see lockForProposal()}. A
     * request still in triage now waits on the client; one already approved
     * (a proposal for extra work) only records it.
     */
    public function proposalSent(ClientRequest $locked, ClientProposal $proposal, ?User $sender): void
    {
        $from = $locked->status;
        $to = self::afterProposalSent($from);
        if ($to !== $from) {
            $locked->status = $to;
            $locked->reviewed_at ??= $this->clock->instant();
            $locked->save();
        }

        $this->recordAs($locked, $sender, $sender->name ?? $locked->workspace->name, RequestSide::Workspace,
            RequestEventType::ProposalSent, $to === $from ? null : $from, $to === $from ? null : $to, $proposal->title);
        $this->notifier->proposalSent($locked, $proposal, $sender);
    }

    /**
     * The client accepted the request's proposal, inside the acceptance's
     * transaction, with the request already locked. The request is approved,
     * on the project the proposal names when it names one; a request already
     * past approval, or finished meanwhile, only records it. When the proposal
     * names none, `$workProjectId` is the project acceptance put the work on
     * (null for a finished request), taken by a request that has none.
     */
    public function proposalAccepted(ClientRequest $locked, ClientProposal $proposal, ?User $signer, string $signerName, ?int $workProjectId = null): void
    {
        $from = $locked->status;
        $to = self::afterProposalAccepted($from);
        if ($to !== $from) {
            $now = $this->clock->instant();
            $locked->status = $to;
            $locked->reviewed_at ??= $now;
            $locked->approved_at ??= $now;
        }
        if ($proposal->client_project_id !== null && $to === RequestStatus::Approved) {
            $locked->client_project_id = (int) $proposal->client_project_id;
        } elseif ($proposal->client_project_id === null) {
            $locked->client_project_id ??= $workProjectId;
        }
        $movedProject = $locked->isDirty('client_project_id');
        if ($locked->isDirty()) {
            $locked->save();
        }
        if ($movedProject) {
            $this->grants->endForRequest($locked, $signer);
        }

        $this->recordAs($locked, $signer, $signerName, RequestSide::Client,
            RequestEventType::ProposalAccepted, $to === $from ? null : $from, $to === $from ? null : $to, $proposal->title);
    }

    /**
     * The client turned the request's proposal down, inside the transaction
     * that recorded it, with the request already locked. The timeline carries
     * the reason on one line and shortened; the proposal keeps it whole.
     */
    public function proposalDeclined(ClientRequest $locked, User $decliner, RequestSide $side, ?string $reason): void
    {
        $this->proposalFellThrough($locked, $decliner, $decliner->name, $side, RequestEventType::ProposalDeclined, $reason === null ? null : Str::squish($reason));
    }

    /**
     * The team took the request's proposal back, inside the transaction that
     * recorded it, with the request already locked. The client is told only of
     * one it had been sent.
     */
    public function proposalWithdrawn(ClientRequest $locked, ClientProposal $proposal, User $manager, bool $wasSent): void
    {
        $this->proposalFellThrough($locked, $manager, $manager->name, RequestSide::Workspace,
            $wasSent ? RequestEventType::ProposalWithdrawn : RequestEventType::ProposalDiscarded, $proposal->title);
    }

    /**
     * The request's proposal lapsed unanswered, inside the transaction that
     * stored it, with the request already locked. Nobody did it, so the event
     * names no person: it carries the workspace's name, whose offer it was.
     */
    public function proposalExpired(ClientRequest $locked, ClientProposal $proposal): void
    {
        $this->proposalFellThrough($locked, null, $locked->workspace->name, RequestSide::Workspace, RequestEventType::ProposalExpired, $proposal->title);
    }

    /** A request waiting on the proposal goes back to review; one past it, or finished, only records what happened. */
    private function proposalFellThrough(ClientRequest $locked, ?User $actor, string $name, RequestSide $side, RequestEventType $type, ?string $detail): void
    {
        $from = $locked->status;
        $to = self::afterProposalFellThrough($from);
        if ($to !== $from) {
            $locked->status = $to;
            $locked->save();
        }

        $this->recordAs($locked, $actor, $name, $side, $type, $to === $from ? null : $from, $to === $from ? null : $to, $detail);
    }

    /** Where sending the request's proposal leaves it: triage waits on the client, anything else stays. */
    public static function afterProposalSent(RequestStatus $status): RequestStatus
    {
        return match ($status) {
            RequestStatus::Submitted, RequestStatus::NeedsInfo, RequestStatus::Reviewing => RequestStatus::ProposalSent,
            RequestStatus::ProposalSent, RequestStatus::Approved, RequestStatus::InProgress, RequestStatus::Delivered,
            RequestStatus::Closed, RequestStatus::Declined, RequestStatus::Withdrawn => $status,
        };
    }

    /** Where accepting the request's proposal leaves it: anything before approval is approved. */
    public static function afterProposalAccepted(RequestStatus $status): RequestStatus
    {
        return match ($status) {
            RequestStatus::Submitted, RequestStatus::NeedsInfo, RequestStatus::Reviewing, RequestStatus::ProposalSent => RequestStatus::Approved,
            RequestStatus::Approved, RequestStatus::InProgress, RequestStatus::Delivered,
            RequestStatus::Closed, RequestStatus::Declined, RequestStatus::Withdrawn => $status,
        };
    }

    /**
     * Where a proposal that was declined, withdrawn or left to expire leaves
     * its request: one waiting on that proposal is back in review, anything
     * else stays, so a finished request is never reopened by it.
     */
    public static function afterProposalFellThrough(RequestStatus $status): RequestStatus
    {
        return match ($status) {
            RequestStatus::ProposalSent => RequestStatus::Reviewing,
            RequestStatus::Submitted, RequestStatus::NeedsInfo, RequestStatus::Reviewing,
            RequestStatus::Approved, RequestStatus::InProgress, RequestStatus::Delivered,
            RequestStatus::Closed, RequestStatus::Declined, RequestStatus::Withdrawn => $status,
        };
    }

    /**
     * Lock the request and, when the caller acted on a version, refuse an
     * older one. The row is re-read under the lock, so every decision after
     * this sees what is committed, never the transaction's snapshot.
     *
     * Its proposal is locked first, as `LockResource` ranks them, and settled
     * here if its offer has lapsed: there is no scheduler to have done it. The
     * version is checked before that, since the caller cannot have seen the
     * settlement. The proposal is the one the caller's copy of the request
     * named, and null when the request has moved to another since.
     *
     * @return array{0: ClientRequest, 1: ClientProposal|null}
     */
    private function lock(ClientRequest $request, ?int $version): array
    {
        $proposal = $request->client_proposal_id === null ? null : ClientProposal::query()
            ->where('workspace_id', $request->workspace_id)
            ->where('client_company_id', $request->client_company_id)
            ->whereKey($request->client_proposal_id)
            ->tap(Locks::forUpdate())
            ->first();
        $locked = ClientRequest::query()
            ->where('workspace_id', $request->workspace_id)
            ->where('client_company_id', $request->client_company_id)
            ->whereKey($request->getKey())
            ->tap(Locks::forUpdate())
            ->firstOrFail();

        if ($version !== null && $locked->lock_version !== $version) {
            throw self::stale();
        }
        if ($proposal !== null && (int) $proposal->id !== (int) $locked->client_proposal_id) {
            $proposal = null;
        }
        if ($proposal !== null && $this->expiry->settle($proposal)) {
            $this->proposalExpired($locked, $proposal);
        }

        return [$locked, $proposal];
    }

    private static function stale(): ValidationException
    {
        return ValidationException::withMessages(['version' => 'This request changed since you opened it. Reload it and try again.']);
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
            'author_workspace_id' => $actor->participant?->id,
            'is_internal' => $internal,
        ]);
    }

    private function record(ClientRequest $request, RequestActor $actor, RequestEventType $type, ?RequestStatus $from, ?RequestStatus $to, ?string $detail = null): void
    {
        $this->recordAs($request, $actor->user, $actor->name(), $actor->side, $type, $from, $to, $detail);
    }

    private function recordAs(ClientRequest $request, ?User $user, string $name, RequestSide $side, RequestEventType $type, ?RequestStatus $from, ?RequestStatus $to, ?string $detail = null): void
    {
        ClientRequestEvent::query()->create([
            'workspace_id' => $request->workspace_id,
            'client_request_id' => $request->id,
            'type' => $type->value,
            'from_status' => $from?->value,
            'to_status' => $to?->value,
            'actor_user_id' => $user?->id,
            'actor_name' => mb_substr($name, 0, 255),
            'actor_side' => $side->value,
            'detail' => $detail === null ? null : Str::limit($detail, RequestEventType::DETAIL_MAX - 1, '…'),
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
