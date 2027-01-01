<?php

namespace Tests\Unit\Billing;

use App\Models\ClientCompany;
use App\Models\ClientStripeCustomer;
use App\Models\Workspace;
use App\Services\Billing\StripePaymentMethodService;
use App\Services\Payments\StripeEventRoute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

#[CoversClass(StripePaymentMethodService::class)]
final class StripeLateAttachmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_late_webhook_can_only_reuse_the_same_active_method_and_cannot_rewrite_it(): void
    {
        $workspace = Workspace::query()->create(['name' => 'Synthetic', 'slug' => 'synthetic']);
        $company = ClientCompany::query()->create(['workspace_id' => $workspace->id, 'name' => 'Synthetic client', 'slug' => 'client']);
        ClientStripeCustomer::query()->create([
            'workspace_id' => $workspace->id, 'client_company_id' => $company->id, 'stripe_customer_id' => 'cus_synthetic',
        ]);
        $service = app(StripePaymentMethodService::class);
        $route = new StripeEventRoute(null, [$workspace->id]);
        $card = ['id' => 'pm_synthetic', 'customer' => 'cus_synthetic', 'type' => 'card', 'card' => ['exp_year' => 2032]];
        $current = $service->attach($card, 'evt_setup', 101, $route);
        $this->assertNotNull($current);

        $card['card']['exp_year'] = 2030;
        $this->assertNull($service->attach($card, 'portal-setup:synthetic', 100));
        $this->assertNull($service->attach(['customer' => 'cus_other'] + $card, 'evt_other_customer', 100, $route));
        $this->assertNull($service->attach(['type' => 'us_bank_account'] + $card, 'evt_other_type', 100, $route));
        $this->assertSame($current->id, $service->attach($card, 'evt_late', 100, $route)?->id);
        $this->assertSame(2032, $current->refresh()->exp_year);
        $current->delete();
        $this->assertNull($service->attach($card, 'evt_after_removal', 100, $route));
        $this->assertSoftDeleted($current);
        $this->assertDatabaseHas('stripe_payment_method_states', ['stripe_event_id' => 'evt_setup', 'provider_created_at' => 101]);
    }
}
