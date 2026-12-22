<?php

namespace App\Http\Requests\Engagement;

use App\Http\Requests\Concerns\ReadsWorkspaceToday;
use App\Support\BusinessDateLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProposalRequest extends FormRequest
{
    use ReadsWorkspaceToday;

    /** The most a proposal asks for one unit of anything, an hour included: minor units. */
    public const int AMOUNT_MAX = 900000000000;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $dates = BusinessDateLimits::planned($this->workspaceToday());

        return [
            'title' => ['required', 'string', 'max:200'],
            'summary' => ['nullable', 'string', 'max:10000'],
            'terms' => ['nullable', 'string', 'max:30000'],
            'valid_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$dates->earliest, 'before_or_equal:'.$dates->latest],
            'currency' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            // Left out, the client's retainer's rate; null, none.
            'hourly_rate_amount' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.self::AMOUNT_MAX],
            'is_visible_to_client' => ['sometimes', 'boolean'],
            'items' => ['sometimes', 'array', 'max:100'],
            'items.*' => ['array:description,quantity,unit_amount,cadence,sort_order'],
            'items.*.description' => ['required', 'string', 'max:1000'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:10000'],
            'items.*.unit_amount' => ['required', 'integer', 'min:0', 'max:'.self::AMOUNT_MAX],
            'items.*.cadence' => ['required', Rule::in(['one_time', 'monthly', 'quarterly', 'semi_annual', 'annual'])],
            'items.*.sort_order' => ['sometimes', 'integer', 'min:0'],
        ];
    }
}
