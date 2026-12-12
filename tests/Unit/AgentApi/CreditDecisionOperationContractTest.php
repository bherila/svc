<?php

namespace Tests\Unit\AgentApi;

use App\Services\AgentApi\Operations\AgentOperationCatalog;
use Bherila\McpLaravelBridge\Capabilities\Effect;
use Bherila\McpLaravelBridge\Capabilities\IdempotencyKey;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;

final class CreditDecisionOperationContractTest extends TestCase
{
    public function test_credit_decisions_require_versioned_idempotent_invoice_writes(): void
    {
        $previous = Container::getInstance();
        new Application(dirname(__DIR__, 3));
        try {
            $operation = (new AgentOperationCatalog)->registry()->find('invoices.credit_decision');
            self::assertNotNull($operation);
            self::assertSame(Effect::LocalWrite, $operation->effect);
            self::assertTrue($operation->idempotent);
            self::assertSame(IdempotencyKey::Header, $operation->safety->idempotencyKey);
            self::assertTrue($operation->safety->expectedVersion);
            self::assertSame(['billing:write', 'billing:read'], $operation->requirement->scopes);
            self::assertSame(['agent.writes.invoices'], $operation->requirement->flags);
        } finally {
            Container::setInstance($previous);
        }
    }
}
