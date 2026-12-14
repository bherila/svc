<?php

namespace App\Services\Requests\Files;

use App\Support\Requests\RequestSide;

/**
 * The side a person reaches a request's files from, and so the door
 * that authorizes them: the workspace side (`ClientRequestPolicy::operate`) or
 * the client's portal (`ClientRequestPolicy::participate`). The portal never
 * falls back to operator authority, even for a person who holds both.
 */
enum RequestFileAudience: string
{
    case Operator = 'operator';
    case Portal = 'portal';

    /** The policy ability that admits this audience to a request. */
    public function ability(): string
    {
        return match ($this) {
            self::Operator => 'operate',
            self::Portal => 'participate',
        };
    }

    /** The side of the request this audience acts on, which the API names in `side`. */
    public function side(): RequestSide
    {
        return match ($this) {
            self::Operator => RequestSide::Workspace,
            self::Portal => RequestSide::Client,
        };
    }

    /** Files attached to internal comments are the workspace's own. */
    public function seesInternal(): bool
    {
        return match ($this) {
            self::Operator => true,
            self::Portal => false,
        };
    }

    public static function fromSide(RequestSide $side): self
    {
        return match ($side) {
            RequestSide::Workspace => self::Operator,
            RequestSide::Client => self::Portal,
        };
    }
}
