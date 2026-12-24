<?php

namespace App\Services\Requests\Files;

use App\Models\ClientRequest;
use App\Models\ClientRequestFile;
use App\Models\User;
use App\Services\SharedProjects\SharedProjectContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Gate;

/**
 * Who may see and add a request's files. It decides nothing about the request
 * itself: whoever the request's policy admits through this route family
 * (`ClientRequestPolicy::operate` for the workspace side, `participate` for a
 * portal contact; both on the relationship, through `ClientRequestVisibility`)
 * may list and download its files and attach files to it. Duplicating those
 * rules here would let the two drift.
 *
 * What it adds is the file-level boundary: every file query is scoped to the
 * request's workspace and the request, and a file attached to an internal
 * comment is shown to the workspace side only, never through the portal
 * (docs/client-requests.md, "Authorization").
 *
 * Signing parts, completing or aborting an upload is the uploader's alone
 * ({@see self::assertUploader()}), from where they declared it: somebody who
 * works for two businesses on the project takes up each one's uploads there
 * ({@see self::uploadsFrom()}).
 */
final class RequestFileAccess
{
    public function canView(User $user, ClientRequest $request, RequestFileAudience $audience): bool
    {
        return Gate::forUser($user)->allows($audience->ability(), $request);
    }

    /** A request the viewer may not see answers 404, as a request in another workspace does. */
    public function assertCanView(User $user, ClientRequest $request, RequestFileAudience $audience): void
    {
        abort_unless($this->canView($user, $request, $audience), 404);
    }

    /** Whoever may see the request through this family may attach files to it. */
    public function canUpload(User $user, ClientRequest $request, RequestFileAudience $audience): bool
    {
        return $this->canView($user, $request, $audience);
    }

    public function assertCanUpload(User $user, ClientRequest $request, RequestFileAudience $audience): void
    {
        abort_unless($this->canUpload($user, $request, $audience), 404);
    }

    /**
     * Whether new files may be added. A subcontractor adds them while the
     * request is open, as they reply; one they already started can still finish.
     */
    public function acceptsFiles(ClientRequest $request, RequestFileAudience $audience): bool
    {
        return $audience !== RequestFileAudience::Subcontractor || ! $request->status->isFinished();
    }

    /** Only the person who declared an upload may sign its parts, complete it or abort it. */
    public function assertUploader(User $user, ClientRequestFile $file): void
    {
        abort_unless($file->uploaded_by_user_id !== null && (int) $file->uploaded_by_user_id === (int) $user->id, 404);
    }

    /**
     * Every file of the request this audience may see, in any state. Callers
     * narrow by state; nothing here is unscoped.
     *
     * @return Builder<ClientRequestFile>
     */
    public function visibleFiles(ClientRequest $request, RequestFileAudience $audience): Builder
    {
        $query = $this->filesOf($request);
        if ($audience->seesInternal()) {
            return $query;
        }

        return $query->where(function (Builder $files) use ($request): void {
            $files->whereNull('client_request_files.client_request_comment_id')
                ->orWhereExists(function (QueryBuilder $comments) use ($request): void {
                    $comments->selectRaw('1')->from('client_request_comments')
                        ->whereColumn('client_request_comments.id', 'client_request_files.client_request_comment_id')
                        ->where('client_request_comments.workspace_id', $request->workspace_id)
                        ->where('client_request_comments.client_request_id', $request->id)
                        ->where('client_request_comments.is_internal', false);
                });
        });
    }

    /**
     * The person's own uploads to the request, in any state, through this
     * audience's door: nobody else's, none they made through another business,
     * and through the portal none on an internal comment even when they made it.
     *
     * @return Builder<ClientRequestFile>
     */
    public function ownUploads(User $user, ClientRequest $request, RequestFileAudience $audience, ?SharedProjectContext $share = null): Builder
    {
        return $this->visibleFiles($request, $audience)
            ->where('client_request_files.uploader_workspace_id', $this->participantWorkspaceId($audience, $share))
            ->where('client_request_files.uploaded_by_user_id', $user->id);
    }

    /**
     * The request's files declared from where the caller stands, whoever
     * declared them: for the uploader's own protocol calls, which
     * {@see self::assertUploader()} then narrows.
     *
     * @return Builder<ClientRequestFile>
     */
    public function uploadsFrom(ClientRequest $request, RequestFileAudience $audience, ?SharedProjectContext $share): Builder
    {
        return $this->filesOf($request)->where('client_request_files.uploader_workspace_id', $this->participantWorkspaceId($audience, $share));
    }

    /**
     * The business a subcontractor stands in, which their files and comments
     * record; null for the host's team and the client. A subcontractor who
     * does not say which is refused, never taken for the host.
     */
    public function participantWorkspaceId(RequestFileAudience $audience, ?SharedProjectContext $share): ?int
    {
        if ($audience !== RequestFileAudience::Subcontractor) {
            return null;
        }
        abort_if($share?->participation === null, 404);

        return $share->participation->participant_workspace_id;
    }

    /**
     * The request's files with no audience filter.
     *
     * @return Builder<ClientRequestFile>
     */
    private function filesOf(ClientRequest $request): Builder
    {
        return ClientRequestFile::query()
            ->where('client_request_files.workspace_id', $request->workspace_id)
            ->where('client_request_files.client_request_id', $request->id);
    }
}
