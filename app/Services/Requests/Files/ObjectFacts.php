<?php

namespace App\Services\Requests\Files;

/** What storage says about an object: its size and its entity tag. */
final readonly class ObjectFacts
{
    public function __construct(
        public int $bytes,
        public ?string $etag,
    ) {}
}
