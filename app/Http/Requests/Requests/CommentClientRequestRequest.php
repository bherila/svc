<?php

namespace App\Http\Requests\Requests;

use App\Services\Requests\RequestFormLimits;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `{ body, internal? }`. Only an operator route may mark a note internal: the
 * portal's routes refuse the field outright rather than ignoring it, so a
 * client never believes a message stayed private when it did not.
 */
class CommentClientRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $portal = $this->routeIs('portal.*');

        return [
            'body' => ['required', 'string', 'max:'.RequestFormLimits::BODY_MAX],
            'internal' => $portal ? ['sometimes', 'nullable', 'declined'] : ['sometimes', 'boolean'],
        ];
    }
}
