<?php

namespace App\Services\Requests\Files;

/**
 * The route family a person reaches a request's files through, and so the door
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

    /** The route name prefix of this family's file routes. */
    public function routePrefix(): string
    {
        return match ($this) {
            self::Operator => 'requests.',
            self::Portal => 'portal.requests.',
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

    public static function fromRouteName(?string $name): self
    {
        return str_starts_with((string) $name, 'portal.') ? self::Portal : self::Operator;
    }
}
