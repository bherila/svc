<?php

namespace App\Services\Requests\Files;

use Carbon\CarbonImmutable;

/**
 * One signed request a browser or agent makes straight to storage: the method,
 * the URL, the headers it must send exactly, and when the URL stops working.
 *
 * The URL is a bearer secret until it expires. It is handed to the caller that
 * asked for it and never persisted, logged, or written to an event or a
 * notification (docs/client-requests.md, "Why the change").
 */
final readonly class SignedTransfer
{
    /** @param array<string, string> $headers */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers,
        public CarbonImmutable $expiresAt,
        /** The part number, for a signed part of a multipart upload. */
        public ?int $part = null,
    ) {}

    /** @return array{method: string, url: string, headers: array<string, string>, expires_at: string, part?: int} */
    public function toArray(): array
    {
        $transfer = [
            'method' => $this->method,
            'url' => $this->url,
            'headers' => $this->headers,
            'expires_at' => $this->expiresAt->toIso8601ZuluString(),
        ];
        if ($this->part !== null) {
            $transfer['part'] = $this->part;
        }

        return $transfer;
    }
}
