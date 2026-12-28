<?php

namespace Tests\Concerns;

use Closure;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Tests\Support\StripeSdkParameters;

/**
 * Answers the Stripe SDK in-process and records which key made each request, so
 * a test can prove a call carried one workspace's key and not another's. The
 * answer closure receives the method, path, params and the key used. Nothing
 * reaches Stripe; every id and key is synthetic.
 */
trait FakesStripeKeys
{
    /** @var list<array{method: string, path: string, params: array<string, mixed>, key: string, idempotency_key: string|null}> */
    protected array $keyedStripeCalls = [];

    /** @param Closure(string, string, array<string, mixed>, string): array{0: array<string, mixed>, 1?: int} $answer */
    protected function fakeStripeKeys(Closure $answer): void
    {
        ApiRequestor::setHttpClient(new class($answer, function (array $call): void {
            $this->keyedStripeCalls[] = $call;
        }) implements ClientInterface
        {

            public function __construct(private readonly Closure $answer, private readonly Closure $record) {}

            /**
             * @param  array<int|string, mixed>  $headers
             * @param  array<string, mixed>  $params
             * @return array{0: string, 1: int, 2: array<string, string>}
             */
            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $key = '';
                $idempotencyKey = null;
                foreach ($headers as $header) {
                    if (is_string($header) && str_starts_with($header, 'Authorization: Bearer ')) {
                        $key = substr($header, strlen('Authorization: Bearer '));
                    }
                    if (is_string($header) && str_starts_with($header, 'Idempotency-Key: ')) {
                        $idempotencyKey = substr($header, strlen('Idempotency-Key: '));
                    }
                }
                $path = (string) parse_url($absUrl, PHP_URL_PATH);
                ($this->record)(['method' => (string) $method, 'path' => $path, 'params' => $params, 'key' => $key, 'idempotency_key' => $idempotencyKey]);
                $answer = StripeSdkParameters::refusal((string) $method, $path, $params) ?? ($this->answer)((string) $method, $path, $params, $key);

                return [json_encode($answer[0], JSON_THROW_ON_ERROR), $answer[1] ?? 200, []];
            }
        });
    }

    protected function restoreStripeKeys(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
    }

    /**
     * A standard answer: the account read, webhook endpoint create and delete,
     * and payment intent create, and the SetupIntent the publishable-key check
     * creates, reads back and cancels. The account id is derived from the key,
     * so two workspaces' keys open two different accounts.
     *
     * The publishable-key check is steered by what the synthetic keys contain:
     * a restricted key with `no_setup_perm` may not create SetupIntents and one
     * with `cancel_fails` cannot cancel them; a publishable key with
     * `otheraccount` belongs to another account (the read finds nothing),
     * `rolledkey` is refused by Stripe, `server5xx` meets a Stripe error and
     * `unreachable` never gets an answer. Any other publishable key belongs to
     * the restricted key's account.
     *
     * @return Closure(string, string, array<string, mixed>, string): array{0: array<string, mixed>, 1?: int}
     */
    protected static function stripeAnswers(array $endpoints = []): Closure
    {
        $issued = [];

        return static function (string $method, string $path, array $params, string $key) use (&$issued, &$endpoints): array {
            if (str_contains($key, 'rejected')) {
                return [['error' => ['type' => 'authentication_error', 'message' => 'Invalid API Key.']], 401];
            }
            $suffix = substr(hash('sha256', $key), 0, 8);
            $live = str_contains($key, '_live_');
            $forbidden = [['error' => ['type' => 'invalid_request_error', 'message' => 'The provided key does not have the required permissions for this endpoint.']], 403];

            return match (true) {
                $path === '/v1/account' => [['id' => 'acct_'.$suffix, 'object' => 'account', 'business_profile' => ['name' => 'Synthetic Business '.$suffix]]],
                // Webhook endpoints are kept per key, so the list shows what that key created
                // (and what a test seeded with seededEndpoint). `no_webhook_read` and
                // `no_webhook_write` keys lack the permission; `webhook_unreachable` never gets an answer.
                $path === '/v1/webhook_endpoints' && $method === 'get' => str_contains($key, 'webhook_unreachable')
                    ? throw new ApiConnectionException('Synthetic network failure.')
                    : (str_contains($key, 'no_webhook_read') ? $forbidden : [['object' => 'list', 'url' => '/v1/webhook_endpoints', 'has_more' => false, 'data' => array_values(array_filter($endpoints, static fn (array $endpoint): bool => in_array($endpoint['_owner'], [$suffix, '*'], true)))]]),
                $path === '/v1/webhook_endpoints' && $method === 'post' => str_contains($key, 'no_webhook_write')
                    ? $forbidden
                    : static::storeEndpoint($endpoints, 'we_'.$suffix, $suffix, $live, $params, 'whsec_'.$suffix),
                str_starts_with($path, '/v1/webhook_endpoints/') && $method === 'post' => str_contains($key, 'no_webhook_write') || ! isset($endpoints[basename($path)])
                    ? ($forbidden)
                    : static::storeEndpoint($endpoints, basename($path), $suffix, $live, $params + ['url' => $endpoints[basename($path)]['url']], null),
                str_starts_with($path, '/v1/webhook_endpoints/') && $method === 'delete' => static::dropEndpoint($endpoints, basename($path)),
                $path === '/v1/payment_intents' && $method === 'post' => [['id' => 'pi_'.$suffix.'_'.substr(hash('sha256', (string) ($params['description'] ?? '')), 0, 6), 'object' => 'payment_intent', 'client_secret' => 'pi_secret_synthetic']],
                $path === '/v1/setup_intents' && $method === 'post' => str_contains($key, 'no_setup_perm')
                    ? [['error' => ['type' => 'invalid_request_error', 'message' => 'The provided key does not have the required permissions for this endpoint.']], 403]
                    : static::issueSetupIntent($issued, $suffix, $params),
                $path === '/v1/setup_intents/'.basename($path) && $method === 'get' && str_starts_with($key, 'pk_') => static::readSetupIntent($issued, basename($path), $key, $params),
                str_ends_with($path, '/cancel') && $method === 'post' => str_contains($key, 'cancel_fails')
                    ? [['error' => ['type' => 'api_error', 'message' => 'Synthetic Stripe failure.']], 500]
                    : [['id' => basename(dirname($path)), 'object' => 'setup_intent', 'status' => 'canceled']],
                default => [['error' => ['type' => 'invalid_request_error', 'message' => 'Unhandled synthetic path '.$path]], 404],
            };
        };
    }

    /**
     * A webhook endpoint to start the fake account with (pass them, keyed by
     * id, to {@see stripeAnswers()}); any key may list it.
     *
     * @param  list<string>  $events
     * @return array<string, array<string, mixed>>
     */
    protected static function seededEndpoint(string $id, string $url, array $events, string $status = 'enabled', bool $live = true): array
    {
        return [$id => ['id' => $id, 'object' => 'webhook_endpoint', 'url' => $url, 'status' => $status, 'livemode' => $live, 'enabled_events' => $events, '_owner' => '*']];
    }

    /**
     * Create or update a fake webhook endpoint. An update keeps the endpoint's
     * owner, mode, status and URL, and replaces its events as Stripe does.
     *
     * @param  array<string, array<string, mixed>>  $endpoints
     * @param  array<string, mixed>  $params
     * @return array{0: array<string, mixed>}
     */
    protected static function storeEndpoint(array &$endpoints, string $id, string $owner, bool $live, array $params, ?string $secret): array
    {
        $existing = $endpoints[$id] ?? null;
        $events = $params['enabled_events'] ?? $existing['enabled_events'] ?? [];
        $endpoint = [
            'id' => $id,
            'object' => 'webhook_endpoint',
            'url' => (string) ($params['url'] ?? $existing['url'] ?? ''),
            'status' => $existing['status'] ?? 'enabled',
            'livemode' => $existing['livemode'] ?? $live,
            'enabled_events' => array_values(is_array($events) ? $events : []),
            '_owner' => $existing['_owner'] ?? $owner,
        ];
        $endpoints[$id] = $endpoint;

        return [$secret === null ? $endpoint : [...$endpoint, 'secret' => $secret]];
    }

    /**
     * @param  array<string, array<string, mixed>>  $endpoints
     * @return array{0: array<string, mixed>}
     */
    protected static function dropEndpoint(array &$endpoints, string $id): array
    {
        unset($endpoints[$id]);

        return [['id' => $id, 'object' => 'webhook_endpoint', 'deleted' => true]];
    }

    /**
     * @param  array<string, string>  $issued  SetupIntent id => client secret
     * @param  array<string, mixed>  $params
     * @return array{0: array<string, mixed>}
     */
    protected static function issueSetupIntent(array &$issued, string $suffix, array $params): array
    {
        $id = 'seti_'.$suffix.'_'.(count($issued) + 1);
        $issued[$id] = $id.'_secret_synthetic';

        return [['id' => $id, 'object' => 'setup_intent', 'status' => 'requires_payment_method', 'usage' => $params['usage'] ?? null, 'client_secret' => $issued[$id]]];
    }

    /**
     * @param  array<string, string>  $issued
     * @param  array<string, mixed>  $params
     * @return array{0: array<string, mixed>, 1?: int}
     */
    protected static function readSetupIntent(array $issued, string $id, string $publishableKey, array $params): array
    {
        if (str_contains($publishableKey, 'unreachable')) {
            throw new ApiConnectionException('Synthetic network failure.');
        }
        $missing = [['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such setupintent: '.$id]], 404];
        if (str_contains($publishableKey, 'rolledkey')) {
            return [['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided.']], 401];
        }
        if (str_contains($publishableKey, 'server5xx')) {
            return [['error' => ['type' => 'api_error', 'message' => 'Synthetic Stripe failure.']], 503];
        }
        if (str_contains($publishableKey, 'otheraccount') || ($issued[$id] ?? null) === null || ($params['client_secret'] ?? null) !== $issued[$id]) {
            return $missing;
        }

        return [['id' => $id, 'object' => 'setup_intent', 'status' => 'requires_payment_method']];
    }
}
