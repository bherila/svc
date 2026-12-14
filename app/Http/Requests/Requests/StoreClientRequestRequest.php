<?php

namespace App\Http\Requests\Requests;

use App\Services\Requests\RequestFormLimits;
use App\Support\Requests\RequestBudgetBand;
use App\Support\Requests\RequestKind;
use App\Support\Requests\RequestPriority;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A new request, from the portal or logged by an operator. The author is the
 * signed-in person, never a field.
 */
class StoreClientRequestRequest extends FormRequest
{
    use ReadsRequestRoute;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $limits = RequestFormLimits::for($this->routeWorkspace());

        return [
            'kind' => ['required', 'string', 'in:'.implode(',', RequestKind::values())],
            'title' => ['required', 'string', 'max:'.RequestFormLimits::TITLE_MAX],
            'body' => ['required', 'string', 'max:'.RequestFormLimits::BODY_MAX],
            'priority' => ['required', 'string', 'in:'.implode(',', RequestPriority::values())],
            'project' => ['nullable', 'string', 'uuid'],
            'needed_by' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$limits->neededByMin->toDateString(), 'before_or_equal:'.$limits->neededByMax->toDateString()],
            'budget_band' => ['nullable', 'string', 'in:'.implode(',', RequestBudgetBand::values())],
        ];
    }
}
