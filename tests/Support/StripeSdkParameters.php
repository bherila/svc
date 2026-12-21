<?php

namespace Tests\Support;

use ReflectionClass;
use ReflectionMethod;

/**
 * The request parameters the installed stripe-php documents for an endpoint.
 *
 * The SDK is generated from Stripe's API description for the version it pins, so
 * a parameter Stripe removed is gone from the method's `@param` shape in the same
 * upgrade. The in-process Stripe fakes ask here and answer an undocumented
 * parameter the way Stripe does, with a 400, instead of accepting anything: that is
 * how `payment_method_types` on a SetupIntent passed CI while Stripe refused it.
 * Top-level names only.
 */
final class StripeSdkParameters
{
    /** @var array<string, list<array{method: string, pattern: string, parameters: list<string>}>> */
    private static array $services = [];

    /**
     * Stripe's refusal of a request that carries a parameter the SDK does not know, or null.
     *
     * @param  array<int|string, mixed>  $params
     * @return array{0: array<string, mixed>, 1: int}|null
     */
    public static function refusal(string $method, string $path, array $params): ?array
    {
        $known = self::of($method, $path);
        $unknown = $known === null ? [] : array_values(array_diff(array_map(strval(...), array_keys($params)), $known));

        return $unknown === [] ? null : [['error' => [
            'type' => 'invalid_request_error',
            'code' => 'parameter_unknown',
            'param' => $unknown[0],
            'message' => 'Received unknown parameter: '.$unknown[0],
        ]], 400];
    }

    /** @return list<string>|null null for an endpoint the SDK does not have */
    public static function of(string $method, string $path): ?array
    {
        $resource = explode('/', $path)[2] ?? '';
        // `/v1/account`, the key's own account, is served by the accounts service.
        $service = str_replace('_', '', ucwords(rtrim($resource, 's'), '_'));
        foreach (self::$services[$service] ??= self::endpoints($service) as $endpoint) {
            if ($endpoint['method'] === strtolower($method) && preg_match($endpoint['pattern'], $path) === 1) {
                return $endpoint['parameters'];
            }
        }

        return null;
    }

    /** @return list<array{method: string, pattern: string, parameters: list<string>}> */
    private static function endpoints(string $service): array
    {
        $class = 'Stripe\\Service\\'.$service.'Service';
        if (! class_exists($class)) {
            return [];
        }
        $endpoints = [];
        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $lines = array_slice(file((string) $method->getFileName()) ?: [], $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);
            preg_match_all("#request(?:Collection)?\\('(get|post|delete)', (?:\\\$this->buildPath\\()?'(/v1/[^']+)'#", implode('', $lines), $requests, PREG_SET_ORDER);
            foreach ($requests as [, $verb, $path]) {
                $endpoints[] = [
                    'method' => $verb,
                    'pattern' => '#^'.str_replace('%s', '[^/]+', $path).'$#D',
                    'parameters' => self::documented((string) $method->getDocComment()),
                ];
            }
        }

        return $endpoints;
    }

    /** @return list<string> the top-level keys of the `$params` array shape */
    private static function documented(string $doc): array
    {
        if (preg_match('#@param null\|array\{(.*)\} \$params#', $doc, $shape) !== 1) {
            return [];
        }
        // Drop nested shapes and generics from the inside out; what is left is `name?: type, name?: type`.
        $flat = $shape[1];
        do {
            $flat = (string) preg_replace('#\{[^{}]*\}|<[^<>]*>#', '', $flat, -1, $dropped);
        } while ($dropped > 0);
        preg_match_all('#(?:^|, )([a-z0-9_]+)\??:#', $flat, $names);

        return $names[1];
    }
}
