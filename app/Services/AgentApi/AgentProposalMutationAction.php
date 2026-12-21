<?php

namespace App\Services\AgentApi;

use App\Http\Requests\Engagement\StoreProposalRequest;
use App\Models\ClientCompany;
use App\Models\ClientProposal;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Engagement\EngagementException;
use App\Services\Engagement\ProposalAccess;
use App\Services\Engagement\ProposalExpired;
use App\Services\Engagement\ProposalMutationAction;
use App\Support\AgentApi\AgentWriteCutover;
use App\Support\Concurrency\Locks;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AgentProposalMutationAction
{
    public function __construct(private readonly AgentMutationExecutor $mutations, private readonly ProposalMutationAction $proposals, private readonly ProposalAccess $access) {}

    /** The acts that answer a proposal: the client's, under one rule. The rest are the workspace managers'. */
    private const array ANSWERS = ['proposals.accept', 'proposals.decline'];

    /** The longest reason a decline carries. */
    public const int DECLINE_REASON_MAX = 1000;

    /** @param array<string,mixed> $payload */
    public function run(User $actor, Workspace $workspace, string $clientId, string $key, string $operation, ?string $proposalId, array $payload): ClientProposal
    {
        abort_unless(AgentWriteCutover::proposals(), 404);
        Validator::make(['key' => $key], ['key' => ['required', 'string', 'max:255']])->validate();
        try {
            $ids = $this->mutate($actor, $workspace, $clientId, $key, $operation, $proposalId, $payload);
        } catch (HttpException $refused) {
            // The refusal rolled back with its receipt; the expiry it found is stored on its own.
            if ($proposalId !== null && $refused->getPrevious() instanceof ProposalExpired) {
                $this->proposals->settleExpiry($workspace, $proposalId);
            }

            throw $refused;
        }

        return $this->access->visible($actor, $workspace)->where('public_id', $ids[0] ?? null)->firstOrFail();
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return list<string>
     */
    private function mutate(User $actor, Workspace $workspace, string $clientId, string $key, string $operation, ?string $proposalId, array $payload): array
    {
        return $this->mutations->run($actor, $workspace, $clientId, $operation, $key, ['proposal_id' => $proposalId, 'body' => $payload], function () use ($actor, $workspace, $operation, $proposalId, $payload): array {
            // Before the lookup, so the refusal is the same whether or not the id exists, and locks nothing.
            if (! in_array($operation, self::ANSWERS, true)) {
                $this->access->requireManager($actor, $workspace);
            }
            $rules = ['expected_version' => ['required', 'string', 'size:64']];
            if ($operation === 'proposals.create') {
                $rules += StoreProposalRequest::inWorkspace($workspace)->rules();
                $rules += ['company_id' => ['required', 'uuid'], 'project_id' => ['sometimes', 'nullable', 'uuid']];
            } else {
                $rules += ['confirm' => ['required', 'boolean', 'accepted']];
                if ($operation === 'proposals.accept') {
                    $rules += ['signer_name' => ['required', 'string', 'max:200'], 'signer_title' => ['nullable', 'string', 'max:200']];
                }
                if ($operation === 'proposals.decline') {
                    $rules += ['reason' => ['nullable', 'string', 'max:'.self::DECLINE_REASON_MAX]];
                }
            }
            Validator::make(['body' => $payload], ['body' => ['required', 'array:'.implode(',', array_filter(array_keys($rules), fn (string $field): bool => ! str_contains($field, '.')))]])->validate();
            $data = Validator::make($payload, $rules)->validate();
            if ($operation !== 'proposals.create') {
                abort_unless(($payload['confirm'] ?? null) === true, 422, 'Confirm must be true.');
            }
            try {
                if ($operation === 'proposals.create') {
                    $company = ClientCompany::query()->where('workspace_id', $workspace->id)->where('public_id', $data['company_id'])->firstOrFail();
                    $proposal = $this->proposals->create($actor, $workspace, $company, $data, $data['expected_version'], $data['project_id'] ?? null);
                } else {
                    $record = ClientProposal::query()->where('workspace_id', $workspace->id)->where('public_id', $proposalId)->tap(Locks::forUpdate())->firstOrFail();
                    $proposal = match ($operation) {
                        'proposals.send' => $this->proposals->send($actor, $workspace, $record, $data['expected_version']),
                        'proposals.accept' => $this->proposals->accept($actor, $workspace, $record, $data['signer_name'], $data['signer_title'] ?? null, $data['expected_version']),
                        'proposals.decline' => $this->proposals->decline($actor, $workspace, $record, $data['reason'] ?? null, $data['expected_version']),
                        'proposals.withdraw' => $this->proposals->withdraw($actor, $workspace, $record, $data['expected_version']),
                        default => throw new \InvalidArgumentException('Unsupported proposal mutation.'),
                    };
                }
            } catch (EngagementException $exception) {
                throw new HttpException(422, $exception->getMessage(), $exception);
            }

            return [$proposal->public_id];
        }, function (array $ids) use ($actor, $workspace, $operation): void {
            if (! in_array($operation, self::ANSWERS, true)) {
                $this->access->requireManager($actor, $workspace);
            }
            $record = $this->access->visible($actor, $workspace)->where('public_id', $ids[0] ?? null)->firstOrFail();
            if (in_array($operation, self::ANSWERS, true)) {
                $this->access->requireAcceptance($actor, $workspace, $record);
            }
        });
    }
}
