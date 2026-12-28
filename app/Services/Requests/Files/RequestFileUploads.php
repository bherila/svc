<?php

namespace App\Services\Requests\Files;

use App\Models\ClientRequest;
use App\Models\ClientRequestComment;
use App\Models\ClientRequestFile;
use App\Models\ClientRequestUploadBatch;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Requests\Files\Videos\RequestVideoFeature;
use App\Services\Requests\Files\Videos\RequestVideoSources;
use App\Services\SharedProjects\SharedProjectContext;
use App\Support\Concurrency\Locks;
use App\Support\WorkspaceClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The upload protocol (docs/client-requests.md, "Upload protocol"): declare,
 * sign parts, complete, abort. SVC signs and records; bytes go straight from
 * the uploader to storage.
 *
 * Every call takes the shared project a subcontractor came through, and is
 * refused without it: what they upload belongs to the business they work for
 * there, and only from there is it taken up again.
 *
 * Network calls to storage are never made while a row lock is held: a
 * completion talks to storage first and then records the outcome with one
 * conditional update that applies only while the file is still open.
 *
 * Nothing is dispatched to a queue (the deployment runs no worker); abandoned
 * uploads are the repair command's.
 */
final class RequestFileUploads
{
    public function __construct(
        private readonly DirectTransferStore $store,
        private readonly RequestFileAccess $access,
        private readonly WorkspaceClock $clock = new WorkspaceClock,
        private readonly ?RequestFileLimits $limits = null,
    ) {}

    /**
     * Record a batch of pending files and hand back what to do with each.
     *
     * @return array{batch: ClientRequestUploadBatch, uploads: list<DeclaredUpload>}
     */
    public function declare(User $actor, ClientRequest $request, RequestFileAudience $audience, DeclaredBatch $batch, ?SharedProjectContext $share = null): array
    {
        $recorded = $this->record($actor, $request, $audience, $batch, $share);

        return ['batch' => $recorded['batch'], 'uploads' => $this->open($recorded['files'])];
    }

    /**
     * The database half of a declaration: check the paths, sizes and quota and
     * record the batch and its pending files, in one transaction, without a
     * call to storage. {@see self::open()} then talks to storage, after the
     * rows commit, so a caller can wrap this half in its own transaction (an
     * idempotency receipt) and never hold a lock across the network.
     *
     * @return array{batch: ClientRequestUploadBatch, files: list<ClientRequestFile>}
     */
    public function record(User $actor, ClientRequest $request, RequestFileAudience $audience, DeclaredBatch $batch, ?SharedProjectContext $share = null): array
    {
        $this->access->assertCanUpload($actor, $request, $audience);
        $from = $this->access->participantWorkspaceId($audience, $share);
        $limits = $this->limits();

        try {
            $paths = RelativePathNormalizer::normalizeBatch(array_map(static fn (DeclaredFile $file): string => $file->relativePath, $batch->files));
        } catch (InvalidRelativePath $invalid) {
            throw ValidationException::withMessages(['files.'.($invalid->index ?? 0).'.relative_path' => [$invalid->getMessage()]]);
        }
        foreach ($batch->files as $index => $file) {
            if ($file->bytes < 0 || $file->bytes > $limits->maxFileBytes) {
                throw ValidationException::withMessages(['files.'.$index.'.bytes' => ['This file is larger than a request file may be.']]);
            }
        }

        $workspace = Workspace::query()->whereKey($request->workspace_id)->firstOrFail();
        $declaredBytes = $batch->totalBytes();
        $commentId = $batch->commentId === null ? null : $this->ownComment($actor, $request, $audience, $from, $batch->commentId);

        [$record, $files] = DB::transaction(function () use ($actor, $request, $batch, $paths, $declaredBytes, $limits, $workspace, $commentId, $audience, $from): array {
            // Serialises declarations on one request, so its quota check and rows are one decision.
            $locked = ClientRequest::query()->where('workspace_id', $request->workspace_id)->whereKey($request->id)
                ->tap(Locks::forUpdate())->firstOrFail();
            // On the locked row: the request may have finished since it was read.
            if (! $this->access->acceptsFiles($locked, $audience)) {
                throw ValidationException::withMessages(['files' => 'This request is finished, so files can no longer be added to it.']);
            }
            $stored = (int) ClientRequestFile::query()->where('workspace_id', $locked->workspace_id)
                ->whereIn('state', ClientRequestFile::QUOTA_STATES)->sum('bytes');
            if (! $limits->withinQuota($stored, $declaredBytes)) {
                throw ValidationException::withMessages(['files' => ['These files would take the workspace past its storage allowance.']]);
            }

            $record = ClientRequestUploadBatch::query()->create([
                'workspace_id' => $locked->workspace_id,
                'client_request_id' => $locked->id,
                'root_name' => $batch->rootName,
                'file_count' => count($batch->files),
                'total_bytes' => $declaredBytes,
                'created_by_user_id' => $actor->id,
            ]);
            $files = [];
            foreach ($batch->files as $index => $declared) {
                $files[] = ClientRequestFile::query()->create([
                    'workspace_id' => $locked->workspace_id,
                    'client_request_id' => $locked->id,
                    'client_request_comment_id' => $commentId,
                    'upload_batch_id' => $record->id,
                    'relative_path' => $paths[$index],
                    'display_name' => RelativePathNormalizer::basename($paths[$index]),
                    'media_type' => $declared->mediaType,
                    'bytes' => $declared->bytes,
                    'object_key' => RequestFileKeys::mint($workspace->public_id, $locked->public_id, RequestVideoFeature::enabled() ? RequestVideoSources::extensionFor($declared->mediaType) : null),
                    'sha256' => $declared->sha256,
                    'state' => ClientRequestFile::STATE_PENDING,
                    'uploaded_by_user_id' => $actor->id,
                    'uploader_workspace_id' => $from,
                ]);
            }

            return [$record, $files];
        });

        return ['batch' => $record, 'files' => $files];
    }

    /**
     * The comment a declaration attaches its files to: one the uploader posted
     * on this request, from the side and the business they upload from. So a
     * contact can never attach to an internal note, and nobody to another
     * person's words or to their own for somebody else.
     */
    private function ownComment(User $actor, ClientRequest $request, RequestFileAudience $audience, ?int $from, string $commentPublicId): int
    {
        $id = ClientRequestComment::query()
            ->where('workspace_id', $request->workspace_id)
            ->where('client_request_id', $request->id)
            ->where('public_id', $commentPublicId)
            ->where('author_user_id', $actor->id)
            ->where('author_side', $audience->side()->value)
            ->where('author_workspace_id', $from)
            ->when(! $audience->seesInternal(), fn (Builder $query) => $query->where('is_internal', false))
            ->value('id');
        if ($id === null) {
            throw ValidationException::withMessages(['comment' => ['Attach files to a comment you posted on this request.']]);
        }

        return (int) $id;
    }

    /**
     * The uploader's own declared files, by public id, in the order asked for:
     * what a replayed declaration answers with. A file that is not theirs, or
     * not this request's, is left out.
     *
     * @param  list<string>  $filePublicIds
     * @return list<ClientRequestFile>
     */
    public function declared(User $actor, ClientRequest $request, RequestFileAudience $audience, array $filePublicIds, ?SharedProjectContext $share = null): array
    {
        $this->access->assertCanUpload($actor, $request, $audience);
        $files = $this->access->uploadsFrom($request, $audience, $share)->whereIn('public_id', $filePublicIds)
            ->where('uploaded_by_user_id', $actor->id)->get()->keyBy('public_id');

        return array_values(array_filter(array_map(static fn (string $id): ?ClientRequestFile => $files->get($id), $filePublicIds)));
    }

    /**
     * Take up the uploader's unfinished files again, by id: what a replayed
     * declaration would answer, for someone who no longer has its key (a page
     * that was reloaded). An open file gets a fresh transfer; one settled since
     * answers with its state and none. A file that is not theirs, or that
     * {@see ResumableUpload::hasExpired()}, is `missing`. Read in one bounded query.
     *
     * @param  list<string>  $filePublicIds
     * @return array{uploads: list<DeclaredUpload>, missing: list<string>}
     */
    public function resume(User $actor, ClientRequest $request, RequestFileAudience $audience, array $filePublicIds, ?SharedProjectContext $share = null): array
    {
        $this->access->assertCanUpload($actor, $request, $audience);
        $ids = array_values(array_unique(array_map('strtolower', $filePublicIds)));
        if ($ids === [] || count($ids) > RequestFileLimits::MAX_FILES_PER_DECLARATION) {
            throw ValidationException::withMessages(['files' => ['Resume between 1 and 1,000 files at a time.']]);
        }
        $found = $this->access->ownUploads($actor, $request, $audience, $share)->whereIn('client_request_files.public_id', $ids)
            ->get()->keyBy('public_id');
        $now = $this->clock->instant();

        $files = [];
        $missing = [];
        foreach ($ids as $id) {
            $file = $found->get($id);
            if ($file instanceof ClientRequestFile && ! ResumableUpload::hasExpired($file, $now)) {
                $files[] = $file;
            } else {
                $missing[] = $id;
            }
        }

        return ['uploads' => $this->open($files), 'missing' => $missing];
    }

    /**
     * The storage half of a declaration, after its rows have committed: one
     * signed PUT for a small file, or a multipart upload opened for a large
     * one. Safe to repeat: a multipart upload already open is reused, and a
     * file no longer pending gets no transfer at all.
     *
     * @param  list<ClientRequestFile>  $files
     * @return list<DeclaredUpload>
     */
    public function open(array $files): array
    {
        $limits = $this->limits();
        $uploads = [];
        foreach ($files as $file) {
            $uploads[] = $this->openOne($file, $limits);
        }

        return $uploads;
    }

    private function openOne(ClientRequestFile $file, RequestFileLimits $limits): DeclaredUpload
    {
        // An upload already opened in parts stays one, whatever the limit has become since.
        if (! $limits->isMultipart($file->bytes) && ! $file->isMultipart()) {
            return $file->state === ClientRequestFile::STATE_PENDING
                ? new DeclaredUpload($file, $this->store->presignPut($file->object_key, $file->media_type, $file->bytes, $this->expires()), null, null)
                : new DeclaredUpload($file, null, null, null);
        }
        if ($file->state === ClientRequestFile::STATE_PENDING && $file->multipart_upload_id === null) {
            // Opened after the rows commit: a failure here leaves a pending row for repair, never an untracked upload.
            $partSize = $limits->partSizeFor($file->bytes);
            $uploadId = $this->store->startMultipart($file->object_key, $file->media_type);
            // One conditional update, as in settle(): the stored id is the cast's ciphertext.
            $stored = (new ClientRequestFile)->forceFill(['multipart_upload_id' => $uploadId])->getAttributes()['multipart_upload_id'];
            $claimed = ClientRequestFile::query()->where('workspace_id', $file->workspace_id)->where('client_request_id', $file->client_request_id)
                ->whereKey($file->id)->where('state', ClientRequestFile::STATE_PENDING)->whereNull('multipart_upload_id')
                ->update(['multipart_upload_id' => $stored, 'part_size' => $partSize, 'state' => ClientRequestFile::STATE_UPLOADING,
                    'lock_version' => DB::raw('lock_version + 1'), 'updated_at' => $this->clock->instant()]);
            if ($claimed === 0) {
                // A concurrent repeat opened it first: keep theirs and drop this one.
                $this->store->abortMultipart($file->object_key, $uploadId);
            }
            $file->refresh();
        }
        if ($file->state !== ClientRequestFile::STATE_UPLOADING || $file->part_size === null) {
            return new DeclaredUpload($file, null, null, null);
        }

        return new DeclaredUpload($file, null, (int) $file->part_size, $limits->partCountFor($file->bytes, (int) $file->part_size));
    }

    /**
     * Signed PUTs for up to 100 parts of the uploader's own multipart upload.
     *
     * @param  list<int>  $partNumbers
     * @return list<SignedTransfer>
     */
    public function signParts(User $actor, ClientRequest $request, RequestFileAudience $audience, string $filePublicId, array $partNumbers, ?SharedProjectContext $share = null): array
    {
        $file = $this->openUpload($actor, $request, $audience, $filePublicId, $share);
        if (! $file->isMultipart() || $file->state !== ClientRequestFile::STATE_UPLOADING) {
            throw ValidationException::withMessages(['parts' => ['This file is uploaded in one request, not in parts.']]);
        }
        $count = $this->limits()->partCountFor($file->bytes, (int) $file->part_size);
        $partNumbers = array_values(array_unique($partNumbers));
        if ($partNumbers === [] || count($partNumbers) > RequestFileLimits::MAX_PARTS_PER_SIGNING) {
            throw ValidationException::withMessages(['parts' => ['Ask for between 1 and 100 parts at a time.']]);
        }
        foreach ($partNumbers as $part) {
            if ($part < 1 || $part > $count) {
                throw ValidationException::withMessages(['parts' => ["This file has parts 1 to {$count}."]]);
            }
        }

        return $this->store->presignParts($file->object_key, (string) $file->multipart_upload_id, $partNumbers, $this->expires());
    }

    /**
     * Finish the uploader's upload: join the parts, check the object against
     * the declaration and make it available. A missing or wrong-sized object is
     * deleted, the file marked failed, and the call refused.
     *
     * @param  list<array{part: int, etag: string}>  $parts  the parts, for a multipart upload; empty for a single PUT
     */
    public function complete(User $actor, ClientRequest $request, RequestFileAudience $audience, string $filePublicId, array $parts, ?SharedProjectContext $share = null): ClientRequestFile
    {
        return $this->finish($this->openUpload($actor, $request, $audience, $filePublicId, $share, allowAvailable: true), $parts);
    }

    /**
     * Finish up to {@see RequestFileLimits::MAX_FILES_PER_COMPLETION} of the
     * uploader's single-PUT uploads in one call, so a folder of small files
     * costs a call per hundred files rather than one per file. Each file is
     * settled on its own, exactly as {@see self::complete()} settles it: one
     * whose object is wrong fails without failing the rest, and says why. A
     * multipart upload is refused here (its parts are listed one file at a
     * time); an id that is not the uploader's open or available file is
     * `missing`. Read in one bounded query.
     *
     * @param  list<string>  $filePublicIds
     * @return array{files: list<array{file: ClientRequestFile, error: string|null}>, missing: list<string>}
     */
    public function completeMany(User $actor, ClientRequest $request, RequestFileAudience $audience, array $filePublicIds, ?SharedProjectContext $share = null): array
    {
        $this->access->assertCanUpload($actor, $request, $audience);
        $ids = array_values(array_unique(array_map('strtolower', $filePublicIds)));
        if ($ids === [] || count($ids) > RequestFileLimits::MAX_FILES_PER_COMPLETION) {
            throw ValidationException::withMessages(['files' => ['Complete between 1 and 100 files at a time.']]);
        }
        $files = $this->access->uploadsFrom($request, $audience, $share)->whereIn('public_id', $ids)
            ->where('uploaded_by_user_id', $actor->id)
            ->whereIn('state', [...ClientRequestFile::OPEN_STATES, ClientRequestFile::STATE_AVAILABLE])
            ->get()->keyBy('public_id');

        $settled = [];
        $missing = [];
        foreach ($ids as $id) {
            $file = $files->get($id);
            if (! $file instanceof ClientRequestFile) {
                $missing[] = $id;

                continue;
            }
            if ($file->isMultipart()) {
                $settled[] = ['file' => $file, 'error' => 'This file was sent in parts: complete it on its own, listing its parts.'];

                continue;
            }
            try {
                $settled[] = ['file' => $this->finish($file, []), 'error' => null];
            } catch (ValidationException $refused) {
                $settled[] = ['file' => $this->reread($file), 'error' => self::firstMessage($refused)];
            }
        }

        return ['files' => $settled, 'missing' => $missing];
    }

    /**
     * Where the uploader's own upload stands: its state and, for an open
     * multipart upload, the parts storage already holds, so a resumed upload
     * sends only the rest and completes with the tags listed here.
     *
     * No parts (null) for an upload still recorded open means storage no longer
     * holds it: it can only be aborted and the file declared again.
     * `tagDigest` says what those tags prove ({@see DirectTransferStore::partTagDigest()}).
     *
     * @return array{file: ClientRequestFile, parts: list<UploadedPart>|null, tagDigest: string|null}
     */
    public function status(User $actor, ClientRequest $request, RequestFileAudience $audience, string $filePublicId, ?SharedProjectContext $share = null): array
    {
        $this->access->assertCanUpload($actor, $request, $audience);
        $file = $this->access->uploadsFrom($request, $audience, $share)->where('public_id', strtolower($filePublicId))->first();
        abort_if($file === null, 404);
        $this->access->assertUploader($actor, $file);
        if (! $file->isMultipart() || $file->state !== ClientRequestFile::STATE_UPLOADING) {
            return ['file' => $file, 'parts' => null, 'tagDigest' => null];
        }

        return [
            'file' => $file,
            'parts' => $this->store->listParts($file->object_key, (string) $file->multipart_upload_id),
            'tagDigest' => $this->store->partTagDigest(),
        ];
    }

    /**
     * Join, check and settle one file the uploader may finish.
     *
     * @param  list<array{part: int, etag: string}>  $parts
     */
    private function finish(ClientRequestFile $file, array $parts): ClientRequestFile
    {
        if ($file->state === ClientRequestFile::STATE_AVAILABLE) {
            return $file;
        }

        if ($file->isMultipart()) {
            if ($parts === []) {
                throw ValidationException::withMessages(['parts' => ['List the parts you uploaded, with the ETag storage returned for each.']]);
            }
            try {
                $this->store->completeMultipart($file->object_key, (string) $file->multipart_upload_id, $parts);
            } catch (TransferRefused $refused) {
                throw ValidationException::withMessages(['parts' => [$refused->getMessage()]]);
            }
        }

        $facts = $this->store->head($file->object_key);
        if ($facts === null || $facts->bytes !== $file->bytes) {
            $this->deleteQuietly($file->object_key);
            $this->settle($file, ClientRequestFile::STATE_FAILED, null);

            throw ValidationException::withMessages(['file' => [$facts === null
                ? 'Nothing arrived in storage for this file. Declare it again to retry.'
                : sprintf('Storage received %s bytes, but %s were declared. Declare the file again to retry.', number_format($facts->bytes), number_format($file->bytes)),
            ]]);
        }

        return $this->settle($file, ClientRequestFile::STATE_AVAILABLE, $facts->etag);
    }

    private function reread(ClientRequestFile $file): ClientRequestFile
    {
        return ClientRequestFile::query()->where('workspace_id', $file->workspace_id)
            ->where('client_request_id', $file->client_request_id)->whereKey($file->id)->firstOrFail();
    }

    private static function firstMessage(ValidationException $refused): string
    {
        foreach ($refused->errors() as $messages) {
            foreach ($messages as $message) {
                return $message;
            }
        }

        // @infection-ignore-all Unreachable: every refusal finish() raises names one message.
        return 'This file could not be completed.';
    }

    /**
     * Cancel the uploader's open upload and remove whatever already reached
     * storage. Repeating it is harmless: an upload the uploader already
     * aborted answers as it stands.
     */
    public function abort(User $actor, ClientRequest $request, RequestFileAudience $audience, string $filePublicId, ?SharedProjectContext $share = null): ClientRequestFile
    {
        $this->access->assertCanUpload($actor, $request, $audience);
        $aborted = $this->access->uploadsFrom($request, $audience, $share)->where('public_id', $filePublicId)->where('state', ClientRequestFile::STATE_DELETED)->first();
        if ($aborted !== null) {
            $this->access->assertUploader($actor, $aborted);

            return $aborted;
        }
        $file = $this->openUpload($actor, $request, $audience, $filePublicId, $share);
        if ($file->isMultipart()) {
            $this->store->abortMultipart($file->object_key, (string) $file->multipart_upload_id);
        }
        $this->deleteQuietly($file->object_key);

        return $this->settle($file, ClientRequestFile::STATE_DELETED, null);
    }

    private function openUpload(User $actor, ClientRequest $request, RequestFileAudience $audience, string $filePublicId, ?SharedProjectContext $share, bool $allowAvailable = false): ClientRequestFile
    {
        $this->access->assertCanUpload($actor, $request, $audience);
        $states = $allowAvailable ? [...ClientRequestFile::OPEN_STATES, ClientRequestFile::STATE_AVAILABLE] : ClientRequestFile::OPEN_STATES;
        $file = $this->access->uploadsFrom($request, $audience, $share)->where('public_id', $filePublicId)->whereIn('state', $states)->first();
        abort_if($file === null, 404);
        $this->access->assertUploader($actor, $file);

        return $file;
    }

    /**
     * Record the outcome only if the file is still open: one conditional update,
     * so a concurrent completion or abort settles it once and the loser reads
     * what the winner wrote. No row lock is needed, and none is held while
     * storage is called.
     */
    private function settle(ClientRequestFile $file, string $state, ?string $etag): ClientRequestFile
    {
        $scoped = static fn () => ClientRequestFile::query()->where('workspace_id', $file->workspace_id)
            ->where('client_request_id', $file->client_request_id)->whereKey($file->id);

        $scoped()->whereIn('state', ClientRequestFile::OPEN_STATES)->update([
            'state' => $state,
            'etag' => $etag,
            'multipart_upload_id' => null,
            'completed_at' => $state === ClientRequestFile::STATE_AVAILABLE ? $this->clock->instant() : null,
            'lock_version' => DB::raw('lock_version + 1'),
            'updated_at' => $this->clock->instant(),
        ]);

        return $scoped()->firstOrFail();
    }

    private function deleteQuietly(string $key): void
    {
        try {
            $this->store->delete($key);
        } catch (Throwable) {
            // The repair command finds an object whose row is failed or deleted.
        }
    }

    private function expires(?Workspace $workspace = null): CarbonImmutable
    {
        return $this->clock->now($workspace)->addMinutes($this->limits()->urlMinutes);
    }

    private function limits(): RequestFileLimits
    {
        return $this->limits ?? RequestFileLimits::fromConfig();
    }
}
