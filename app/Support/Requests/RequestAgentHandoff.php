<?php

namespace App\Support\Requests;

/**
 * "Open in an agent" on a request page (docs/client-requests.md, "Web UI"):
 * the reference a person pastes into an MCP client, the sentence to ask it,
 * and where this viewer connects one - the workspace's MCP setup page for the
 * team, the portal's for a client. Offered only while SVC serves MCP with
 * OAuth, the same condition that page states as "available"; otherwise there
 * is nothing to connect to and the card is not drawn. Database-free.
 */
final readonly class RequestAgentHandoff
{
    private function __construct(
        public string $reference,
        public bool $withFiles,
        public string $setupUrl,
    ) {}

    public static function offer(bool $mcpEnabled, bool $oauthEnabled, string $reference, bool $withFiles, string $setupUrl): ?self
    {
        return $mcpEnabled && $oauthEnabled ? new self($reference, $withFiles, $setupUrl) : null;
    }

    /** What to ask an agent; "and download its files" only when there are files it may fetch. */
    public function suggestion(): string
    {
        return $this->withFiles
            ? "Get request {$this->reference} from SVC and download its files"
            : "Get request {$this->reference} from SVC";
    }

    /** @return array{reference: string, suggestion: string, setup_url: string} */
    public function toArray(): array
    {
        return [
            'reference' => $this->reference,
            'suggestion' => $this->suggestion(),
            'setup_url' => $this->setupUrl,
        ];
    }
}
