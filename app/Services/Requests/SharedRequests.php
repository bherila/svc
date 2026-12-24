<?php

namespace App\Services\Requests;

use App\Models\ClientProjectParticipation;
use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\ClientRequestParticipant;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\Files\RequestFileAudience;
use App\Services\Requests\Files\RequestFileDoor;
use App\Services\Requests\Files\RequestFilesPanel;
use App\Services\SharedProjects\SharedProjectAccess;
use App\Services\SharedProjects\SharedProjectContext;
use App\Support\Concurrency\Locks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A subcontractor's side of the client requests opened to them, reached
 * through the shared project they are on (docs/client-requests.md,
 * "Subcontractors"). The caller stands in their own workspace; the request is
 * the host's. Every entry point starts from {@see self::share()}, so an active
 * participation was decided before a request is looked for, and then from
 * {@see ClientRequestVisibility::forSubcontractor()}.
 *
 * What they are shown is listed here field by field, never the host's payload
 * with things taken out: not the client's name, the budget, a proposal, the
 * reason a request was declined, who on the team holds it, or an internal note
 * or file. The people in the conversation are named, as they signed it.
 */
final class SharedRequests
{
    public const int PAGE_SIZE = 50;

    public const int COMMENT_LIMIT = RequestPages::TIMELINE_LIMIT;

    public function __construct(
        private readonly SharedProjectAccess $shares,
        private readonly ClientRequestVisibility $visibility,
        private readonly RequestWorkflow $workflow,
        private readonly RequestStanding $standing,
        private readonly RequestFilesPanel $files,
        private readonly RequestCommentAuthors $authors,
    ) {}

    /** The shared project as a participant stands at it; 404 for the host, who works its requests as its own. */
    public function share(User $user, Workspace $workspace, string $project): SharedProjectContext
    {
        $context = $this->shares->resolve($user, $workspace, $project);
        abort_if($context === null || $context->participation === null, 404);

        return $context;
    }

    /** The request by its id or reference (REQ-0147), if it is open to this person here; 404 otherwise. */
    public function find(User $user, SharedProjectContext $share, string $reference): RequestFileDoor
    {
        $scope = $this->scope($user, $share);
        $request = preg_match('/^REQ-([0-9]{1,8})$/i', $reference, $match) === 1
            ? $scope->where('client_requests.number', (int) $match[1])->first()
            : $scope->where('client_requests.public_id', strtolower($reference))->first();
        abort_if($request === null, 404);

        return new RequestFileDoor($request, RequestFileAudience::Subcontractor, $share);
    }

    /**
     * The requests open to this person on the project, newest first.
     *
     * @return array{data: list<array<string, mixed>>, next_cursor: int|null}
     */
    public function list(User $user, SharedProjectContext $share, ?int $cursor = null, int $limit = self::PAGE_SIZE): array
    {
        $rows = $this->scope($user, $share)
            ->when($cursor !== null, fn (Builder $query) => $query->where('client_requests.number', '<', $cursor))
            ->withCount(['comments as comment_count' => fn (Builder $comments) => $this->conversation($comments, $share)])
            ->orderByDesc('client_requests.number')
            ->limit($limit + 1)
            ->get();
        $next = null;
        if ($rows->count() > $limit) {
            $rows = $rows->take($limit)->values();
            $next = $rows->last()?->number;
        }
        $this->standing->apply($rows, $share->host);

        return [
            'data' => array_values($rows->map(fn (ClientRequest $request): array => $this->summary($request, $share))->all()),
            'next_cursor' => $next,
        ];
    }

    /**
     * The request and its conversation; its files manifest when asked for and
     * request files are on.
     *
     * @return array<string, mixed>
     */
    public function present(User $user, RequestFileDoor $door, bool $withFiles): array
    {
        $share = $this->shareOf($door);
        $request = $this->scope($user, $share)->whereKey($door->request->id)
            ->withCount(['comments as comment_count' => fn (Builder $comments) => $this->conversation($comments, $share)])
            ->first();
        abort_if($request === null, 404);
        $this->standing->apply([$request], $share->host);

        $comments = $this->conversation(ClientRequestComment::query(), $share)
            ->where('client_request_id', $request->id)
            ->orderByDesc('id')
            ->limit(self::COMMENT_LIMIT + 1)
            ->get();
        $listed = $comments->take(self::COMMENT_LIMIT)->reverse()->values();
        $workspaces = $this->authors->workspaceNames($listed);

        return [
            ...$this->summary($request, $share),
            'body' => $request->body,
            'can_comment' => ! $request->status->isFinished(),
            'comments' => array_values($listed->map(static fn (ClientRequestComment $comment): array => [
                'id' => $comment->public_id,
                'author_name' => $comment->author_name,
                'author_side' => $comment->author_side->value,
                'author_workspace_name' => $workspaces[$comment->public_id] ?? null,
                'body' => $comment->body,
                'created_at' => ($comment->created_at ?? $request->submitted_at)->toIso8601ZuluString(),
            ])->all()),
            'comments_truncated' => $comments->count() > self::COMMENT_LIMIT,
            'files' => $withFiles ? $this->files->manifest($user, $request, RequestFileAudience::Subcontractor) : null,
        ];
    }

    /**
     * `shared-projects/request`: the same fields, with the page's URLs.
     *
     * @return array<string, mixed>
     */
    public function page(User $user, RequestFileDoor $door): array
    {
        $share = $this->shareOf($door);
        $request = $this->present($user, $door, false);
        /** @var list<array{id: string, author_name: string, author_side: string, author_workspace_name: string|null, body: string, created_at: string}> $comments */
        $comments = $request['comments'];
        unset($request['comments'], $request['files']);
        $attachments = $this->files->commentAttachments($user, $door->request, $door->audience, array_column($comments, 'id'));
        $path = ['workspace' => $share->viewerWorkspace->public_id, 'project' => $share->project->public_id, 'request' => $door->request->public_id];

        return [
            'request' => $request,
            'timeline' => array_map(static fn (array $comment): array => [
                ...$comment, 'type' => 'comment', 'summary' => null, 'internal' => false, 'attachments' => $attachments[$comment['id']] ?? [],
            ], $comments),
            'comment_url' => $request['can_comment'] === true ? route('agent-api.v1.shared-projects.requests.comments.store', $path, absolute: false) : null,
            'body_max' => RequestFormLimits::BODY_MAX,
            'files' => $this->files->present($user, $door->request, $door->audience, $share),
            'interrupted_uploads' => fn (): ?array => $this->files->interruptedUploads($user, $door->request, $door->audience, $share),
            'project_url' => route('shared-projects.show', [$share->viewerWorkspace, $share->project->public_id], absolute: false),
        ];
    }

    /**
     * Reply in the conversation, which the client reads. The request and the
     * grant are locked and read again first, so a reply cannot land after the
     * request was closed to its author.
     */
    public function comment(User $user, RequestFileDoor $door, string $body): ClientRequestComment
    {
        $share = $this->shareOf($door);

        return DB::transaction(function () use ($user, $door, $share, $body): ClientRequestComment {
            $locked = ClientRequest::query()->where('workspace_id', $share->host->id)
                ->where('client_project_id', $share->project->id)->whereKey($door->request->id)
                ->tap(Locks::forUpdate())->first();
            abort_if($locked === null, 404);
            $held = ClientRequestParticipant::query()
                ->where('workspace_id', $share->host->id)->where('client_request_id', $locked->id)
                ->where('participation_id', $share->participation?->id)
                ->whereIn('grantee_key', [ClientRequestParticipant::WHOLE_WORKSPACE, $user->id])
                ->whereNotNull('active_marker')
                ->tap(Locks::forUpdate())->first();
            abort_if($held === null, 404);

            return $this->workflow->comment($locked, RequestActor::subcontractor($user, $share->viewerWorkspace), $body, false);
        });
    }

    /** @return Builder<ClientRequest> */
    private function scope(User $user, SharedProjectContext $share): Builder
    {
        abort_unless($share->participation instanceof ClientProjectParticipation, 404);

        return $this->visibility->forSubcontractor($user, $share->participation);
    }

    private function shareOf(RequestFileDoor $door): SharedProjectContext
    {
        abort_if($door->share === null, 404);

        return $door->share;
    }

    /**
     * @param  Builder<ClientRequestComment>  $comments
     * @return Builder<ClientRequestComment>
     */
    private function conversation(Builder $comments, SharedProjectContext $share): Builder
    {
        return $comments->where('client_request_comments.workspace_id', $share->host->id)->where('client_request_comments.is_internal', false);
    }

    /** @return array<string, mixed> */
    private function summary(ClientRequest $request, SharedProjectContext $share): array
    {
        return [
            'id' => $request->public_id,
            'reference' => $request->reference(),
            'title' => $request->title,
            'kind' => $request->kind->value,
            'kind_label' => $request->kind->label(),
            'status' => $request->status->value,
            'status_label' => $request->status->label(),
            'priority' => $request->priority->value,
            'priority_label' => $request->priority->label(),
            'project' => ['id' => $share->project->public_id, 'name' => (string) $share->project->name],
            'host_workspace_name' => (string) $share->host->name,
            'requested_by_name' => $request->requested_by_name,
            'comment_count' => (int) ($request->comment_count ?? 0),
            'needed_by' => $request->needed_by?->toDateString(),
            'submitted_at' => $request->submitted_at->toIso8601ZuluString(),
            'updated_at' => ($request->updated_at ?? $request->submitted_at)->toIso8601ZuluString(),
            'web_url' => url(route('shared-projects.requests.show', [$share->viewerWorkspace, $share->project->public_id, $request->public_id], absolute: false)),
        ];
    }
}
