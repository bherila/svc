<?php

namespace App\Services\AgentApi;

use App\Exceptions\AccessMutationRefused;
use App\Exceptions\PortalInvitationFailed;
use App\Models\AgentMutationAudit;
use App\Models\AgentMutationReceipt;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Access\AccessRefusal;
use App\Support\Concurrency\Locks;
use App\Support\WorkspaceClock;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class AgentMutationExecutor
{
    public function __construct(private readonly WorkspaceClock $clock = new WorkspaceClock) {}

    /**
     * Whether this key already has a receipt, so {@see self::run()} will only
     * replay it or refuse it. For work that cannot be undone and has to
     * happen before the mutation's transaction: a refused mutation leaves no
     * receipt, so a request that was turned down is new again.
     */
    public function hasReceipt(User $user, Workspace $workspace, string $clientId, string $operation, string $key): bool
    {
        return AgentMutationReceipt::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)
            ->where('oauth_client_id', $clientId)->where('operation', $operation)->where('idempotency_key', $key)->exists();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  callable(): list<string>  $callback
     * @param  (callable(list<string>): void)|null  $replayGuard
     * @param  (callable(list<string>): array<string, mixed>)|null  $responseSnapshot
     * @param  (callable(string, list<string>): list<string>)|null  $auditIds  the ids each operation's audit row names, from the stored result; all of them when null
     * @return list<string>
     */
    public function run(
        User $user,
        Workspace $workspace,
        string $clientId,
        string $operation,
        string $key,
        array $payload,
        callable $callback,
        ?callable $replayGuard = null,
        ?string $additionalAuditOperation = null,
        ?callable $responseSnapshot = null,
        ?callable $auditIds = null,
    ): array {
        $digest = hash('sha256', json_encode($this->canonicalize($payload), JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($user, $workspace, $clientId, $operation, $key, $digest, $callback, $replayGuard, $additionalAuditOperation, $responseSnapshot, $auditIds): array {
                app(LegacyAgentReceiptNamespace::class)->reserve($user, $workspace, $clientId, $operation, $key);
                // Keep the compatibility reservation when replaying an existing receipt.
                // createOrFirst isolates a duplicate insert in a savepoint, not this transaction.
                $receipt = AgentMutationReceipt::query()->where('workspace_id', $workspace->id)->tap(Locks::forUpdate())->createOrFirst([
                    'user_id' => $user->id,
                    'workspace_id' => $workspace->id,
                    'oauth_client_id' => $clientId,
                    'operation' => $operation,
                    'idempotency_key' => $key,
                ], [
                    'request_digest' => $digest,
                    'status' => 'pending',
                    'result_public_ids' => [],
                ]);
                if (! $receipt->wasRecentlyCreated) {
                    abort_unless(hash_equals($receipt->request_digest, $digest), 409, 'The idempotency key was already used with a different request.');
                    abort_unless($receipt->status === 'completed', 409, 'The original mutation is still being processed.');
                    $ids = $this->ids($receipt);
                    if ($replayGuard !== null) {
                        $replayGuard($ids);
                    }
                    $this->audit($user, $workspace, $clientId, $operation, $this->auditedIds($auditIds, $operation, $ids), 'replay');
                    if ($additionalAuditOperation !== null) {
                        $this->audit($user, $workspace, $clientId, $additionalAuditOperation, $this->auditedIds($auditIds, $additionalAuditOperation, $ids), 'replay');
                    }

                    return $ids;
                }
                $ids = $callback();
                $receipt->forceFill([
                    'status' => 'completed',
                    'result_public_ids' => $ids,
                    'response_snapshot' => $responseSnapshot === null ? null : $responseSnapshot($ids),
                    'completed_at' => $this->clock->instant(),
                ])->save();
                $this->audit($user, $workspace, $clientId, $operation, $this->auditedIds($auditIds, $operation, $ids), 'success');
                if ($additionalAuditOperation !== null) {
                    $this->audit($user, $workspace, $clientId, $additionalAuditOperation, $this->auditedIds($auditIds, $additionalAuditOperation, $ids), 'success');
                }

                return $ids;
            });
        } catch (Throwable $exception) {
            $this->auditFailure($user, $workspace, $clientId, $operation, $exception);
            if ($additionalAuditOperation !== null) {
                $this->auditFailure($user, $workspace, $clientId, $additionalAuditOperation, $exception);
            }

            throw $exception;
        }
    }

    /**
     * An audited write with no receipt, for an operation whose path is its
     * identity - a PUT or DELETE on a natural key (#457) - so repeating it is
     * the same write and there is nothing to replay. The write and its
     * success audit commit together; a refusal is audited as failed, with the
     * same categories {@see self::run()} records.
     *
     * @param  callable(): list<string>  $callback  the write, returning the public ids it touched
     * @return list<string>
     */
    public function runIdempotentByPath(User $user, Workspace $workspace, string $clientId, string $operation, callable $callback): array
    {
        try {
            return DB::transaction(function () use ($user, $workspace, $clientId, $operation, $callback): array {
                $ids = $callback();
                $this->audit($user, $workspace, $clientId, $operation, $ids, 'success');

                return $ids;
            });
        } catch (Throwable $exception) {
            $this->auditFailure($user, $workspace, $clientId, $operation, $exception);

            throw $exception;
        }
    }

    /**
     * @param  (callable(string, list<string>): list<string>)|null  $auditIds
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function auditedIds(?callable $auditIds, string $operation, array $ids): array
    {
        return $auditIds === null ? $ids : $auditIds($operation, $ids);
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map($this->canonicalize(...), $value);
        }

        ksort($value);

        return array_map($this->canonicalize(...), $value);
    }

    /** @return list<string> */
    private function ids(AgentMutationReceipt $receipt): array
    {
        $ids = $receipt->getAttribute('result_public_ids');
        if (! is_array($ids) || ! array_is_list($ids)) {
            throw new \UnexpectedValueException('The stored mutation result is invalid.');
        }
        foreach ($ids as $id) {
            if (! is_string($id)) {
                throw new \UnexpectedValueException('The stored mutation result is invalid.');
            }
        }

        return $ids;
    }

    /** @param list<string> $ids */
    private function audit(User $user, Workspace $workspace, string $clientId, string $operation, array $ids, string $outcome, ?string $errorCategory = null): void
    {
        AgentMutationAudit::query()->create([
            'user_id' => $user->id,
            'oauth_client_id' => $clientId,
            'workspace_id' => $workspace->id,
            'operation' => $operation,
            'affected_public_ids' => $ids,
            'request_id' => (string) Str::uuid(),
            'outcome' => $outcome,
            'error_category' => $errorCategory,
        ]);
    }

    private function auditFailure(User $user, Workspace $workspace, string $clientId, string $operation, Throwable $exception): void
    {
        try {
            $this->audit($user, $workspace, $clientId, $operation, [], 'failed', $this->errorCategory($exception));
        } catch (Throwable) {
            Log::warning('Agent mutation failure audit could not be recorded.', [
                'workspace_id' => $workspace->public_id,
                'operation' => $operation,
            ]);
        }
    }

    private function errorCategory(Throwable $exception): string
    {
        if ($exception instanceof AccessMutationRefused) {
            return match ($exception->reason) {
                AccessRefusal::NotAuthorized => 'forbidden',
                AccessRefusal::PortalRevisionConflict, AccessRefusal::InvitationNotOpen => 'conflict',
                AccessRefusal::OwnerProtected, AccessRefusal::SelfChange, AccessRefusal::AlreadyStaff,
                AccessRefusal::NotStaff, AccessRefusal::UnsupportedRole, AccessRefusal::AlreadyPortalMember,
                AccessRefusal::NotPortalMember, AccessRefusal::ProjectOutsideCompany, AccessRefusal::ProjectsWithCompanyScope,
                AccessRefusal::AccountExists, AccessRefusal::AddressInUse, AccessRefusal::InviterNotBound => 'domain',
            };
        }
        if ($exception instanceof PortalInvitationFailed) {
            return match ($exception->status) {
                403 => 'forbidden',
                409 => 'conflict',
                422 => 'validation',
                default => 'http_error',
            };
        }
        if ($exception instanceof ValidationException) {
            return 'validation';
        }
        if ($exception instanceof AuthorizationException) {
            return 'forbidden';
        }
        if ($exception instanceof ModelNotFoundException) {
            return 'not_found';
        }
        if ($exception instanceof HttpExceptionInterface) {
            return match ($exception->getStatusCode()) {
                403 => 'forbidden',
                404 => 'not_found',
                409 => 'conflict',
                422 => 'validation',
                default => 'http_error',
            };
        }
        if ($exception instanceof DomainException) {
            return 'domain';
        }

        return 'internal';
    }
}
