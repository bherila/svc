<?php

namespace Tests\Unit\Billing;

use App\Services\Billing\StripePaymentMethodState;
use App\Services\Payments\StripeEventRoute;
use App\Support\Billing\StripeEventOutsideConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(StripePaymentMethodState::class)]
final class StripePaymentMethodStateTest extends TestCase
{
    public function test_only_a_known_attachment_can_identify_a_late_receipt(): void
    {
        $route = new StripeEventRoute(null, [7]);
        $attached = new StripePaymentMethodState(1, 7, 3, 5, 'attached', 101);
        $detached = new StripePaymentMethodState(1, 7, 3, 5, 'detached', 101);
        $unmapped = new StripePaymentMethodState(1, null, null, null, 'attached', 101);

        $this->assertTrue($attached->canAttributeLateAttachment($route));
        $this->assertTrue($attached->canAttributeLateAttachment(new StripeEventRoute(null, null)));
        $this->assertFalse($attached->canAttributeLateAttachment(null));
        $this->assertFalse($detached->canAttributeLateAttachment($route));
        $this->assertFalse($unmapped->canAttributeLateAttachment($route));

        $this->expectException(StripeEventOutsideConnection::class);
        $attached->canAttributeLateAttachment(new StripeEventRoute(null, [8]));
    }
}
