<?php

namespace Tests\Unit\Requests;

use App\Support\Requests\RequestAgentHandoff;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** "Open in an agent" as data: when it is offered, and what it says. Database-free. */
#[CoversClass(RequestAgentHandoff::class)]
final class RequestAgentHandoffTest extends TestCase
{
    public function test_it_is_offered_only_while_mcp_and_its_oauth_are_both_on(): void
    {
        $this->assertNotNull(RequestAgentHandoff::offer(true, true, 'REQ-0147', true, '/mcp'));
        $this->assertNull(RequestAgentHandoff::offer(false, true, 'REQ-0147', true, '/mcp'));
        $this->assertNull(RequestAgentHandoff::offer(true, false, 'REQ-0147', true, '/mcp'));
        $this->assertNull(RequestAgentHandoff::offer(false, false, 'REQ-0147', true, '/mcp'));
    }

    public function test_it_asks_for_the_files_only_when_there_are_files_to_fetch(): void
    {
        $this->assertSame(
            ['reference' => 'REQ-0147', 'suggestion' => 'Get request REQ-0147 from SVC and download its files', 'setup_url' => '/workspaces/w/mcp'],
            RequestAgentHandoff::offer(true, true, 'REQ-0147', true, '/workspaces/w/mcp')?->toArray(),
        );
        $this->assertSame(
            ['reference' => 'REQ-0002', 'suggestion' => 'Get request REQ-0002 from SVC', 'setup_url' => '/portal/c/mcp'],
            RequestAgentHandoff::offer(true, true, 'REQ-0002', false, '/portal/c/mcp')?->toArray(),
        );
    }

    public function test_the_suggestion_is_readable_on_its_own(): void
    {
        $withFiles = RequestAgentHandoff::offer(true, true, 'REQ-0147', true, '/mcp');
        $withoutFiles = RequestAgentHandoff::offer(true, true, 'REQ-0002', false, '/mcp');
        $this->assertNotNull($withFiles);
        $this->assertNotNull($withoutFiles);

        $this->assertSame('Get request REQ-0147 from SVC and download its files', $withFiles->suggestion());
        $this->assertSame('Get request REQ-0002 from SVC', $withoutFiles->suggestion());
    }
}
