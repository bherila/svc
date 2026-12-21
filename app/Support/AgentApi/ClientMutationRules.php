<?php

namespace App\Support\AgentApi;

use App\Http\Requests\Engagement\StoreAgreementRequest;
use App\Http\Requests\Engagement\UpdateAgreementRequest;
use App\Http\Requests\StoreClientCompanyRequest;
use App\Http\Requests\UpdateClientCompanyRequest;
use App\Models\ClientAgreement;
use App\Models\Workspace;
use Illuminate\Support\Arr;

/**
 * The validation MCP applies to client and agreement writes, taken from the web
 * forms' own requests rather than restated.
 *
 * A rule copied here would be a second opinion about what a valid client or
 * agreement is, and the two would drift the first time one form tightened. The
 * field lists the tools read from a call are `array_keys()` of these, for the
 * same reason.
 */
final class ClientMutationRules
{
    /** @return array<string, list<mixed>> */
    public static function clientCreate(): array
    {
        return (new StoreClientCompanyRequest)->rules();
    }

    /**
     * The Manage form sends every field, so its rules demand `name`, `billing_email`
     * and `is_active`. An MCP edit sends only what it changes, so the presence
     * demands relax to `sometimes` while every constraint on the value stays.
     *
     * @return array<string, list<mixed>>
     */
    public static function clientUpdate(): array
    {
        return array_map(
            static fn (array $rules): array => array_map(
                static fn (mixed $rule): mixed => $rule === 'required' || $rule === 'present' ? 'sometimes' : $rule,
                $rules,
            ),
            (new UpdateClientCompanyRequest)->rules(),
        );
    }

    /**
     * Without `source_proposal`: MCP does not materialise agreements from proposals.
     *
     * @return array<string, list<mixed>>
     */
    public static function agreementCreate(Workspace $workspace): array
    {
        return Arr::except(StoreAgreementRequest::inWorkspace($workspace)->rules(), ['source_proposal']);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, list<mixed>>
     */
    public static function agreementUpdate(Workspace $workspace, ClientAgreement $agreement, array $input): array
    {
        return UpdateAgreementRequest::editing($workspace, $agreement, $input)->rules();
    }

    /**
     * The fields an MCP call may name, before its workspace is looked up.
     *
     * @return list<string>
     */
    public static function agreementCreateFields(): array
    {
        return array_keys(Arr::except((new StoreAgreementRequest)->rules(), ['source_proposal']));
    }

    /** @return list<string> */
    public static function agreementUpdateFields(): array
    {
        return array_keys((new UpdateAgreementRequest)->rules());
    }
}
