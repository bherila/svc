<?php

namespace App\Http\Requests\Requests;

use App\Services\Requests\RequestFormLimits;
use App\Support\Requests\RequestBudgetBand;
use App\Support\Requests\RequestKind;
use App\Support\Requests\RequestPriority;
use Illuminate\Foundation\Http\FormRequest;

/**
 * An operator's edit. Every field but `version` may be left out and keeps its
 * value; one that is sent is held to the same rules as a new request.
 */
class UpdateClientRequestRequest extends FormRequest
{
    use ReadsRequestRoute;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $limits = RequestFormLimits::for($this->routeWorkspace(), $this->routeRequest()?->needed_by);

        return [
            'version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'kind' => ['sometimes', 'required', 'string', 'in:'.implode(',', RequestKind::values())],
            'title' => ['sometimes', 'required', 'string', 'max:'.RequestFormLimits::TITLE_MAX],
            'body' => ['sometimes', 'required', 'string', 'max:'.RequestFormLimits::BODY_MAX],
            'priority' => ['sometimes', 'required', 'string', 'in:'.implode(',', RequestPriority::values())],
            'project' => ['sometimes', 'nullable', 'string', 'uuid'],
            'needed_by' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.$limits->neededByMin->toDateString(), 'before_or_equal:'.$limits->neededByMax->toDateString()],
            'budget_band' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', RequestBudgetBand::values())],
            'assignee' => ['sometimes', 'nullable', 'string', 'uuid'],
        ];
    }
}
