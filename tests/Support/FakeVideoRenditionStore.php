<?php

namespace Tests\Support;

use App\Services\Requests\Files\Videos\VideoRenditionStore;
use Carbon\CarbonImmutable;
use RuntimeException;

/** The transcoder's output bucket, in memory. */
final class FakeVideoRenditionStore implements VideoRenditionStore
{
    /** @var array<string, string> */
    public array $objects = [];

    /** @var list<string> */
    public array $read = [];

    public bool $down = false;

    public function read(string $key, int $maxBytes): ?string
    {
        $this->read[] = $key;
        if ($this->down) {
            throw new RuntimeException('Synthetic storage outage.');
        }
        $body = $this->objects[$key] ?? null;

        return $body === null || strlen($body) > $maxBytes ? null : $body;
    }

    public function presignGet(string $key, string $contentType, CarbonImmutable $expires): string
    {
        return 'https://videos.storage.example.test/'.$key.'?type='.urlencode($contentType).'&expires='.$expires->getTimestamp();
    }
}
