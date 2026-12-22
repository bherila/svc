<?php

namespace Tests\Unit\Billing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripeSdkParameters;

/** The Stripe fakes refuse what the installed SDK does not document; this pins that they can tell. */
final class StripeSdkParametersTest extends TestCase
{
    /**
     * Every endpoint the application calls, with the top-level parameters it sends.
     *
     * @return array<string, array{0: string, 1: string, 2: list<string>}>
     */
    public static function requestsTheApplicationMakes(): array
    {
        return [
            'saved method customer' => ['post', '/v1/customers', ['name', 'metadata']],
            'default method' => ['post', '/v1/customers/cus_1', ['invoice_settings']],
            'read a customer' => ['get', '/v1/customers/cus_1', []],
            'save a method' => ['post', '/v1/setup_intents', ['customer', 'usage', 'allowed_payment_method_types', 'metadata']],
            'read a setup' => ['get', '/v1/setup_intents/seti_1', ['client_secret']],
            'cancel a key check' => ['post', '/v1/setup_intents/seti_1/cancel', []],
            'read a method' => ['get', '/v1/payment_methods/pm_1', []],
            'detach a method' => ['post', '/v1/payment_methods/pm_1/detach', []],
            'portal payment' => ['post', '/v1/payment_intents', ['amount', 'currency', 'description', 'metadata', 'customer', 'payment_method']],
            'autopay payment' => ['post', '/v1/payment_intents', ['amount', 'currency', 'customer', 'payment_method', 'off_session', 'confirm', 'description', 'metadata']],
            'read a payment' => ['get', '/v1/payment_intents/pi_1', []],
            'cancel a payment' => ['post', '/v1/payment_intents/pi_1/cancel', []],
            'refunds' => ['get', '/v1/refunds', ['charge', 'payment_intent', 'created', 'limit', 'expand', 'starting_after']],
            'disputes' => ['get', '/v1/disputes', ['charge', 'payment_intent', 'created', 'limit', 'expand', 'starting_after']],
            'charges' => ['get', '/v1/charges', ['payment_intent', 'limit', 'expand']],
            'read a charge' => ['get', '/v1/charges/ch_1', ['expand']],
            'payout entries' => ['get', '/v1/balance_transactions', ['payout', 'limit', 'expand']],
            'read an entry' => ['get', '/v1/balance_transactions/txn_1', []],
            'payouts' => ['get', '/v1/payouts', ['limit', 'created']],
            'the key\'s account' => ['get', '/v1/account', []],
            'country currencies' => ['get', '/v1/country_specs/US', []],
            'create an endpoint' => ['post', '/v1/webhook_endpoints', ['url', 'enabled_events', 'description']],
            'list endpoints' => ['get', '/v1/webhook_endpoints', ['limit']],
            'subscribe an endpoint' => ['post', '/v1/webhook_endpoints/we_1', ['enabled_events']],
            'delete an endpoint' => ['delete', '/v1/webhook_endpoints/we_1', []],
        ];
    }

    /** @param list<string> $sent */
    #[DataProvider('requestsTheApplicationMakes')]
    public function test_the_installed_sdk_documents_every_parameter_the_application_sends(string $method, string $path, array $sent): void
    {
        $known = StripeSdkParameters::of($method, $path);

        $this->assertIsArray($known, 'The installed SDK has no such endpoint.');
        $this->assertSame([], array_values(array_diff($sent, $known)));
        $this->assertNull(StripeSdkParameters::refusal($method, $path, array_fill_keys($sent, 'x')));
    }

    public function test_a_parameter_stripe_removed_is_refused(): void
    {
        foreach (['/v1/setup_intents', '/v1/payment_intents'] as $path) {
            $refusal = StripeSdkParameters::refusal('POST', $path, ['customer' => 'cus_1', 'payment_method_types' => ['card']]);

            $this->assertSame([400, 'payment_method_types'], [$refusal[1] ?? null, $refusal[0]['error']['param'] ?? null]);
        }
    }

    public function test_an_endpoint_the_sdk_does_not_have_is_not_judged(): void
    {
        $this->assertNull(StripeSdkParameters::of('post', '/v1/synthetic_things'));
        $this->assertNull(StripeSdkParameters::refusal('post', '/v1/synthetic_things', ['anything' => 1]));
    }
}
