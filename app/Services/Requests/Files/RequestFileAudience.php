<?php

namespace App\Services\Requests\Files;

use App\Support\Requests\RequestSide;

/**
 * The side a person reaches a request's files from, and so the door
 * that authorizes them: the workspace side (`ClientRequestPolicy::operate`) or
 * the client's portal (`ClientRequestPolicy::participate`), or a shared project
 * the request was opened to a subcontractor under (`contribute`). None falls
 * back to another's authority, even for a person who holds both.
 */
enum RequestFileAudience: string
{
    case Operator = 'operator';
    case Portal = 'portal';
    case Subcontractor = 'subcontractor';

    /** The policy ability that admits this audience to a request. */
    public function ability(): string
    {
        return match ($this) {
            self::Operator => 'operate',
            self::Portal => 'participate',
            self::Subcontractor => 'contribute',
        };
    }

    /** The side of the request this audience acts on, which the API names in `side`. */
    public function side(): RequestSide
    {
        return match ($this) {
            self::Operator, self::Subcontractor => RequestSide::Workspace,
            self::Portal => RequestSide::Client,
        };
    }

    /** Files attached to internal comments are the workspace's own. */
    public function seesInternal(): bool
    {
        return match ($this) {
            self::Operator => true,
            self::Portal, self::Subcontractor => false,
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
