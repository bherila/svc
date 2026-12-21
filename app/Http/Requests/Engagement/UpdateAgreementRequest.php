<?php

namespace App\Http\Requests\Engagement;

use App\Http\Requests\Concerns\ReadsWorkspaceToday;
use App\Models\ClientAgreement;
use App\Models\Workspace;
use App\Support\BusinessDateLimits;
use App\Support\Engagement\AgreementTermRules;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Correcting an agreement that was recorded wrong.
 *
 * Every field is `sometimes`, and that is the whole design: the rename control
 * sends a title and nothing else, and a request that omits a term must leave
 * that term alone rather than blanking it. A `nullable` field that is *present*
 * and null is a deliberate erasure - "this agreement states no hourly rate" -
 * and the workflow writes it as such. Absent and null are different answers
 * here, and the distinction is what keeps a two-field form from quietly
 * clearing the nine terms it never showed.
 *
 * Terms are taken in the units the columns hold - minor currency units and
 * whole minutes - rather than in hours and dollars. The conversion happens once,
 * in the form that collects them, so nothing here has to decide what `1.75`
 * meant.
 *
 * What is deliberately not editable: `status`, `activated_at`, `signed_at` and
 * the signature fields. Those are lifecycle, they have their own endpoints that
 * record activity and enforce the order of events, and an agreement that can be
 * marked signed by editing a form is an agreement nobody signed.
 */
class UpdateAgreementRequest extends FormRequest
{
    use ReadsWorkspaceToday;

    private ?ClientAgreement $edited = null;

    /**
     * The rules of one edit made without a routed form request, as the agent
     * API makes it: {@see self::rules()} compares the dates sent with those
     * the agreement holds.
     *
     * @param  array<string, mixed>  $input
     */
    public static function editing(Workspace $workspace, ClientAgreement $agreement, array $input): self
    {
        $request = self::inWorkspace($workspace);
        $request->edited = $agreement;
        $request->replace($input);

        return $request;
    }

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $agreement = $this->edited ?? $this->route('clientAgreement');
        $agreement = $agreement instanceof ClientAgreement ? $agreement : null;
        $dates = BusinessDateLimits::agreementTerms($this->workspaceToday());
        // The terms form sends both dates back with every edit.
        $starts = $dates->orUnchanged($this->input('starts_on'), $agreement?->starts_on?->toDateString());
        $ends = $dates->orUnchanged($this->input('ends_on'), $agreement?->ends_on?->toDateString());

        return [
            'title' => ['sometimes', 'required', 'string', 'max:200'],
            // Required when present, for the same reason the create request
            // requires it (#147): `client_agreements.starts_on` is NOT NULL
            // because a null had seven incompatible readings.
            'starts_on' => ['sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:'.$starts->earliest, 'before_or_equal:'.$starts->latest],
            // The ordering of the two dates is checked in `withValidator`
            // rather than with `after_or_equal:starts_on`, because a request
            // that changes only the end date carries no start for the rule to
            // read - and a rule with nothing to compare against passes
            // anything, including an end date before the start.
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.$ends->earliest, 'before_or_equal:'.$ends->latest],
            'billing_cadence' => AgreementTermRules::rule('billing_cadence', 'sometimes', 'required'),
            'currency' => AgreementTermRules::rule('currency', 'sometimes', 'required'),
            'agreement_text' => AgreementTermRules::rule('agreement_text', 'sometimes', 'nullable'),
            'is_visible_to_client' => ['sometimes', 'boolean'],
            'show_deferred_backlog_to_client' => ['sometimes', 'boolean'],

            'hourly_rate_amount' => AgreementTermRules::rule('hourly_rate_amount', 'sometimes', 'nullable'),
            'retainer_amount' => AgreementTermRules::rule('retainer_amount', 'sometimes', 'nullable'),
            'retainer_minutes' => AgreementTermRules::rule('retainer_minutes', 'sometimes', 'nullable'),
            'period_retainer_amount' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'period_retainer_minutes' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'catch_up_threshold_minutes' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'rollover_months' => AgreementTermRules::rule('rollover_months', 'sometimes', 'nullable'),
            // No vocabulary: nothing in the billing engine reads this column,
            // and the importer records that the source expressed rollover
            // through `rollover_months` instead. Free text, so a wrong value
            // can be corrected rather than becoming permanent because no list
            // admits it.
            'rollover_policy' => ['sometimes', 'nullable', 'string', 'max:40'],
            'first_cycle_proration' => AgreementTermRules::rule('first_cycle_proration', 'sometimes', 'nullable'),
            'bill_overage_interim' => ['sometimes', 'nullable', 'boolean'],
            // Cancellation terms (CAN-1). A package agreement starts with its
            // version's; any agreement may carry them. Null minimum: none.
            'notice_days' => AgreementTermRules::rule('notice_days', 'sometimes', 'required'),
            'minimum_term_months' => AgreementTermRules::rule('minimum_term_months', 'sometimes', 'nullable'),
            'cancellation_mode' => AgreementTermRules::rule('cancellation_mode', 'sometimes', 'required'),
        ];
    }

    /**
     * The two dates are only ever meaningful as a pair.
     *
     * Whichever of them this request carries is compared against the value the
     * row will actually hold afterwards, so changing one at a time cannot
     * produce an agreement that ends before it starts.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $agreement = $this->route('clientAgreement');

            if (self::datesRunBackwards($this->all(), $agreement instanceof ClientAgreement ? $agreement : null)) {
                $validator->errors()->add('ends_on', 'The agreement cannot end before it starts.');
            }
        });
    }

    /**
     * Whether the dates this input would leave the agreement with run backwards.
     *
     * Static and free of the request so MCP applies the same rule the web form
     * does: whichever date the input omits is read from the stored agreement.
     *
     * @param  array<string, mixed>  $input
     */
    public static function datesRunBackwards(array $input, ?ClientAgreement $stored): bool
    {
        $startsOn = array_key_exists('starts_on', $input)
            ? $input['starts_on']
            : $stored?->starts_on?->toDateString();

        $endsOn = array_key_exists('ends_on', $input)
            ? $input['ends_on']
            : $stored?->ends_on?->toDateString();

        return is_string($startsOn) && is_string($endsOn) && $endsOn < $startsOn;
    }
}
