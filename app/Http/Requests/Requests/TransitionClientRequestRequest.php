<?php

namespace App\Http\Requests\Requests;

use App\Services\Requests\RequestFormLimits;
use App\Support\Requests\RequestTransition;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `{ transition, version, message? }`. Any transition key is accepted here;
 * whether this side may take it from the current status is the workflow's
 * decision, under the request's lock.
 */
class TransitionClientRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'transition' => ['required', 'string', 'in:'.implode(',', array_map(static fn (RequestTransition $case): string => $case->value, RequestTransition::cases()))],
            'version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'message' => ['nullable', 'string', 'max:'.RequestFormLimits::MESSAGE_MAX],
        ];
    }
}
