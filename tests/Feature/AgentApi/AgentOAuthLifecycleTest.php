<?php

namespace Tests\Feature\AgentApi;

use App\Http\Controllers\Api\V1\AgentConnectionController;
use App\Models\AgentPrincipal;
use App\Models\User;
use App\Services\Credentials\AgentCredentialSelection;
use App\Services\Credentials\CredentialRevoker;
use App\Services\Credentials\RevocationRefused;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\Auth\OAuthClient;
use BWH\Auth\Http\Middleware\EnforceOAuthPkce;
use BWH\Auth\Http\Middleware\EnforceOAuthResourceIndicator;
use BWH\Auth\Http\Middleware\EnsureOAuthServerEnabled;
use BWH\Auth\Http\Middleware\ExpectOAuthResource;
use BWH\Auth\OAuth\Server\OAuthResourceIndicator;
use BWH\Auth\OAuth\Server\ResourceAccessTokenRepository;
use BWH\Auth\OAuth\Server\ResourceAuthCodeRepository;
use BWH\Auth\OAuth\Server\ResourceClient;
use BWH\Auth\OAuth\Server\ResourceRefreshTokenRepository;
use Closure;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Bridge\AccessTokenRepository as PassportAccessTokenRepository;
use Laravel\Passport\Bridge\AuthCodeRepository as PassportAuthCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository as PassportRefreshTokenRepository;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;
use RuntimeException;
use Tests\TestCase;

final class AgentOAuthLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const string MCP = 'mcp';

    private const string REST = 'rest';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureSigningKeys();
    }

    public function test_full_code_refresh_rotation_connection_revoke_and_rejected_refresh_flow(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerClient();
        $verifier = $this->verifier();
        $code = $this->authorize($user, $clientId, $verifier);

        $exchange = $this->exchangeCode($clientId, $code, $verifier, OAuthResourceIndicator::resource(self::MCP))
            ->assertOk()
            ->assertJsonStructure(['access_token', 'refresh_token', 'expires_in']);
        $this->assertStringContainsString('no-store', (string) $exchange->headers->get('Cache-Control'));
        $tokens = $exchange->json();
        $firstAccess = Passport::token()->newQuery()->where('client_id', $clientId)->sole();
        $this->assertSame(OAuthResourceIndicator::resource(self::MCP), $firstAccess->resource_uri);
        $claims = OAuthResourceIndicator::tokenClaims($tokens['access_token']);
        $this->assertSame(config('bherila-auth.oauth_server.issuer'), $claims['iss'] ?? null);
        $this->assertSame(OAuthResourceIndicator::resource(self::MCP), $claims['resource'] ?? null);
        $this->assertContains(OAuthResourceIndicator::resource(self::MCP), $claims['aud'] ?? []);
        $this->assertDatabaseHas('oauth_refresh_tokens', [
            'access_token_id' => $firstAccess->id,
            'resource_uri' => OAuthResourceIndicator::resource(self::MCP),
        ]);
        $this->assertNotNull(Passport::client()->newQuery()->findOrFail($clientId)->last_used_at);

        $rotated = $this->refresh($clientId, $tokens['refresh_token'], OAuthResourceIndicator::resource(self::MCP))
            ->assertOk()
            ->assertJsonStructure(['access_token', 'refresh_token'])
            ->json();
        $this->assertNotSame($tokens['refresh_token'], $rotated['refresh_token']);
        $newAccess = Passport::token()->newQuery()->where('client_id', $clientId)->where('id', '!=', $firstAccess->id)->sole();
        $revocation = $this->withToken($rotated['access_token'])
            ->deleteJson("/api/v1/connections/{$newAccess->id}")
            ->assertNoContent();
        $this->assertStringContainsString('no-store', (string) $revocation->headers->get('Cache-Control'));
        $this->assertTrue((bool) $newAccess->fresh()->revoked);

        // Reuse is covered independently by AgentOAuthContractTest. Here the
        // caller explicitly disconnects while its rotated credential is live.
        $this->refresh($clientId, $tokens['refresh_token'], OAuthResourceIndicator::resource(self::MCP))
            ->assertBadRequest()
            ->assertJsonPath('error', 'invalid_grant');
        $this->refresh($clientId, $rotated['refresh_token'], OAuthResourceIndicator::resource(self::MCP))
            ->assertBadRequest()
            ->assertJsonPath('error', 'invalid_grant');
        $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $newAccess->id, 'revoked' => true]);
    }

    public function test_wrong_resource_is_rejected_without_consuming_a_retryable_code_or_refresh_token(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerClient();
        $verifier = $this->verifier();
        $code = $this->authorize($user, $clientId, $verifier);
        $wrong = url('/api/other');

        $codeFailure = $this->exchangeCode($clientId, $code, $verifier, $wrong)
            ->assertBadRequest()
            ->assertJsonPath('error', 'invalid_target');
        $this->assertStringNotContainsString($wrong, $codeFailure->getContent());
        $this->assertDatabaseHas('oauth_auth_codes', ['client_id' => $clientId, 'revoked' => false]);

        $tokens = $this->exchangeCode($clientId, $code, $verifier, OAuthResourceIndicator::resource(self::MCP))->assertOk()->json();
        $access = Passport::token()->newQuery()->where('client_id', $clientId)->where('revoked', false)->latest('created_at')->firstOrFail();
        $refreshFailure = $this->refresh($clientId, $tokens['refresh_token'], $wrong)
            ->assertBadRequest()
            ->assertJsonPath('error', 'invalid_target');
        $this->assertStringNotContainsString($wrong, $refreshFailure->getContent());
        $this->assertFalse((bool) $access->fresh()->revoked);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $access->id, 'revoked' => false]);
        $this->refresh($clientId, $tokens['refresh_token'], OAuthResourceIndicator::resource(self::MCP))->assertOk();
    }

    public function test_v011_package_owns_the_resource_repositories_schema_and_middleware_order(): void
    {
        $this->assertInstanceOf(ResourceAccessTokenRepository::class, app(PassportAccessTokenRepository::class));
        $this->assertInstanceOf(ResourceAuthCodeRepository::class, app(PassportAuthCodeRepository::class));
        $this->assertInstanceOf(ResourceRefreshTokenRepository::class, app(PassportRefreshTokenRepository::class));
        // SVC's subclass of the package's ResourceClient, which keeps its resource enforcement.
        $this->assertSame(OAuthClient::class, Passport::clientModel());
        $this->assertInstanceOf(ResourceClient::class, Passport::client());
        $this->assertTrue(Schema::hasColumns('oauth_clients', [
            'dynamically_registered_at',
            'last_used_at',
            'scopes',
        ]));
        $this->assertTrue(Schema::hasColumn('oauth_auth_codes', 'resource_uri'));
        $this->assertTrue(Schema::hasColumn('oauth_access_tokens', 'resource_uri'));
        $this->assertTrue(Schema::hasColumn('oauth_refresh_tokens', 'resource_uri'));
        $migration = require database_path('migrations/2026_09_02_000000_add_oauth_server_metadata.php');
        $migration->up();
        $migration->up();

        foreach (['passport.authorizations.authorize', 'passport.authorizations.approve', 'passport.token'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route);
            $middleware = app('router')->gatherRouteMiddleware($route);
            $enabled = array_search(EnsureOAuthServerEnabled::class, $middleware, true);
            $pkce = array_search(EnforceOAuthPkce::class, $middleware, true);
            $resource = array_search(EnforceOAuthResourceIndicator::class, $middleware, true);
            $this->assertIsInt($enabled);
            $this->assertIsInt($pkce);
            $this->assertIsInt($resource);
            $this->assertLessThan($pkce, $enabled);
            $this->assertLessThan($resource, $pkce);
        }

        foreach ([
            'agent-api.v1.mcp' => self::MCP,
            'agent-api.v1.connections.destroy' => self::MCP,
            'agent-api.v1.context' => self::REST,
        ] as $name => $resource) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $middleware = app('router')->gatherRouteMiddleware($route);
            $expected = array_search(ExpectOAuthResource::class.':'.$resource, $middleware, true);
            $authenticated = array_search(Authenticate::class.':api', $middleware, true);
            $this->assertIsInt($expected, $name);
            $this->assertIsInt($authenticated, $name);
            $this->assertLessThan($authenticated, $expected, $name);
        }
    }

    /**
     * Generic OAuth clients never send RFC 8707 `resource`, so an omitted one
     * means the REST resource, /api/v1 (#384). A different explicit resource
     * and a scope gain on refresh are still refused, and a refusal consumes
     * nothing.
     */
    public function test_an_omitted_resource_binds_to_the_api_and_a_different_one_or_a_scope_gain_fails_without_consuming_credentials(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerClient();
        $verifier = $this->verifier();
        $code = $this->authorize($user, $clientId, $verifier, null);

        $this->exchangeCode($clientId, $code, $verifier, 'https://other.example.test/api/v1')
            ->assertBadRequest();
        $this->assertDatabaseHas('oauth_auth_codes', [
            'client_id' => $clientId,
            'revoked' => false,
        ]);

        $tokens = $this->exchangeCode($clientId, $code, $verifier, null)->assertOk()->json();
        $access = Passport::token()->newQuery()
            ->where('client_id', $clientId)
            ->where('revoked', false)
            ->sole();
        $this->assertSame(OAuthResourceIndicator::resource(self::REST), $access->resource_uri);

        $this->refresh($clientId, $tokens['refresh_token'], 'https://other.example.test/api/v1')
            ->assertBadRequest();
        $this->refresh(
            $clientId,
            $tokens['refresh_token'],
            null,
            ['scope' => implode(' ', [AgentApiScopes::IDENTITY_READ, AgentApiScopes::PROJECTS_READ])],
        )->assertBadRequest()->assertJsonPath('error', 'invalid_scope');

        $this->assertFalse((bool) $access->fresh()->revoked);
        $this->assertDatabaseHas('oauth_refresh_tokens', [
            'access_token_id' => $access->id,
            'revoked' => false,
        ]);
        $refreshed = $this->refresh($clientId, $tokens['refresh_token'], null)->assertOk()->json();
        $this->assertSame(
            OAuthResourceIndicator::resource(self::REST),
            OAuthResourceIndicator::tokenClaims($refreshed['access_token'])['resource'] ?? null,
        );
    }

    public function test_refresh_resource_survives_a_purge_and_a_missing_access_token_is_refused(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerClient();
        $verifier = $this->verifier();
        $code = $this->authorize($user, $clientId, $verifier);
        $tokens = $this->exchangeCode($clientId, $code, $verifier, OAuthResourceIndicator::resource(self::MCP))
            ->assertOk()
            ->json();
        $claims = OAuthResourceIndicator::tokenClaims($tokens['access_token']);
        $accessTokenId = $claims['jti'] ?? null;
        $this->assertIsString($accessTokenId);
        $this->assertDatabaseHas('oauth_refresh_tokens', [
            'access_token_id' => $accessTokenId,
            'resource_uri' => OAuthResourceIndicator::resource(self::MCP),
        ]);

        // The purge keeps an expired access token while its refresh token is live.
        Passport::token()->newQuery()->whereKey($accessTokenId)->update(['expires_at' => now()->subDays(60)]);
        $this->assertSame(0, Artisan::call('passport:purge --expired --hours=744'));
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $accessTokenId]);

        $refreshed = $this->refresh($clientId, $tokens['refresh_token'], OAuthResourceIndicator::resource(self::MCP))
            ->assertOk()
            ->json();
        $refreshedClaims = OAuthResourceIndicator::tokenClaims($refreshed['access_token']);
        $this->assertSame(OAuthResourceIndicator::resource(self::MCP), $refreshedClaims['resource'] ?? null);
        $this->assertContains(OAuthResourceIndicator::resource(self::MCP), $refreshedClaims['aud'] ?? []);

        // Passport refuses a refresh token whose access token row is gone.
        Passport::token()->newQuery()->whereKey($refreshedClaims['jti'])->delete();
        $this->refresh($clientId, $refreshed['refresh_token'], OAuthResourceIndicator::resource(self::MCP))
            ->assertBadRequest()
            ->assertJsonPath('error', 'invalid_grant');
    }

    public function test_bound_token_requires_an_explicit_matching_route_resource(): void
    {
        $user = User::factory()->create();
        $restClient = $this->registerClient();
        $verifier = $this->verifier();
        $rest = $this->exchangeCode($restClient, $this->authorize($user, $restClient, $verifier, self::REST), $verifier, OAuthResourceIndicator::resource(self::REST))
            ->assertOk()
            ->json('access_token');
        $mcpClient = $this->registerClient();
        $mcp = $this->exchangeCode($mcpClient, $this->authorize($user, $mcpClient, $verifier), $verifier, OAuthResourceIndicator::resource(self::MCP))
            ->assertOk()
            ->json('access_token');
        $this->assertIsString($rest);
        $this->assertIsString($mcp);

        Auth::forgetGuards();
        $this->withToken($rest)->getJson('/api/v1/context')->assertOk();
        Auth::forgetGuards();
        $this->mcpInitialize($mcp)->assertOk();

        // An endpoint is its own audience: neither token crosses to the other.
        Auth::forgetGuards();
        $this->mcpInitialize($rest)->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($mcp)->getJson('/api/v1/context')->assertUnauthorized();

        Route::get('/api/unmarked-oauth-test', static fn () => response()->json(['ok' => true]))
            ->middleware('auth:api');
        foreach ([$rest, $mcp] as $token) {
            Auth::forgetGuards();
            $this->withToken($token)->getJson('/api/unmarked-oauth-test')->assertUnauthorized();
        }
    }

    public function test_legacy_dynamic_client_without_scope_metadata_fails_closed(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerClient();
        Passport::client()->newQuery()->whereKey($clientId)->update(['scopes' => null]);
        $verifier = $this->verifier();

        $response = $this->actingAs($user, 'web')->get('/oauth/authorize?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => 'http://127.0.0.1:3210/callback',
            'response_type' => 'code',
            'scope' => AgentApiScopes::MCP_USE,
            'state' => 'legacy-client-state',
            'code_challenge' => $this->base64Url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'resource' => OAuthResourceIndicator::resource(self::MCP),
        ], '', '&', PHP_QUERY_RFC3986));

        $response->assertRedirect();
        $this->assertStringContainsString('error=invalid_scope', (string) $response->headers->get('Location'));
        $this->assertStringContainsString('state=legacy-client-state', (string) $response->headers->get('Location'));
        $this->assertDatabaseCount('oauth_auth_codes', 0);
    }

    public function test_disabling_oauth_issuance_closes_metadata_registration_authorization_and_token_routes(): void
    {
        config(['bherila-auth.oauth_server.enabled' => false]);

        foreach ([
            $this->getJson('/.well-known/oauth-authorization-server'),
            $this->getJson('/.well-known/oauth-protected-resource/api/v1'),
            $this->getJson('/.well-known/oauth-protected-resource/api/v1/mcp'),
        ] as $response) {
            $response->assertNotFound()->assertJsonPath('error', 'not_found');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }

        $registration = $this->postJson('/oauth/register', [
            'client_name' => 'Disabled client',
            'redirect_uris' => ['https://client.example.test/callback'],
        ])->assertNotFound()->assertJsonPath('error', 'not_found');
        $this->assertStringContainsString('no-store', (string) $registration->headers->get('Cache-Control'));

        foreach ([
            $this->getJson('/oauth/authorize'),
            $this->postJson('/oauth/token', ['grant_type' => 'refresh_token']),
            $this->postJson('/oauth/token/refresh'),
        ] as $response) {
            $response->assertNotFound()->assertJsonPath('error', 'not_found');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
    }

    public function test_disabling_oauth_issuance_does_not_disable_a_valid_existing_resource_credential(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerClient();
        $verifier = $this->verifier();
        $code = $this->authorize($user, $clientId, $verifier, self::REST);
        $token = $this->exchangeCode($clientId, $code, $verifier, OAuthResourceIndicator::resource(self::REST))
            ->assertOk()
            ->json('access_token');
        $this->assertIsString($token);

        config(['bherila-auth.oauth_server.enabled' => false]);
        Auth::forgetGuards();

        $this->withToken($token)->getJson('/api/v1/context')->assertOk();
    }

    /**
     * Emergency containment (#456): an operator cuts off one person's
     * connections to one client, then all of them, with no SQL and no token of
     * the person's to do it with - and another person's connection to the same
     * client is never touched.
     */
    public function test_emergency_revocation_cuts_off_one_person_s_connections_by_client_then_all(): void
    {
        $person = User::factory()->create();
        $bystander = User::factory()->create();
        $first = $this->registerClient();
        $second = $this->registerClient();
        $resource = OAuthResourceIndicator::resource(self::MCP);
        $connect = function (User $user, string $clientId) use ($resource): array {
            $verifier = $this->verifier();

            return $this->exchangeCode($clientId, $this->authorize($user, $clientId, $verifier), $verifier, $resource)->assertOk()->json();
        };
        $purged = $connect($person, $first);
        $onSecond = $connect($person, $second);
        $neighbour = $connect($bystander, $first);
        // Passport purged this access row; its refresh token lives on alone.
        Passport::token()->newQuery()->whereKey(OAuthResourceIndicator::tokenClaims($purged['access_token'])['jti'])->delete();
        // A consent the connector has not yet exchanged.
        $this->authorize($person, $first, $this->verifier());
        $this->assertSame(1, Passport::authCode()->newQuery()->where('user_id', $person->id)->where('revoked', false)->count());

        $this->assertSame(0, Artisan::call('svc:auth:revoke-connections', ['--apply' => true, 'user_public_id' => $person->public_id, '--client' => $first]));
        $this->assertSame(['access_tokens' => 0, 'refresh_tokens' => 1, 'authorization_codes' => 1, 'unattributed_refresh_tokens' => 0], json_decode(trim(Artisan::output()), true));
        $this->refresh($first, $purged['refresh_token'], $resource)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        Auth::forgetGuards();
        $this->mcpInitialize($onSecond['access_token'])->assertOk();
        $onSecond = $this->refresh($second, $onSecond['refresh_token'], $resource)->assertOk()->json();

        $this->assertSame(0, Artisan::call('svc:auth:revoke-connections', ['--apply' => true, 'user_public_id' => $person->public_id]));
        $this->assertSame(['access_tokens' => 1, 'refresh_tokens' => 1, 'authorization_codes' => 0, 'unattributed_refresh_tokens' => 0], json_decode(trim(Artisan::output()), true));
        Auth::forgetGuards();
        $this->mcpInitialize($onSecond['access_token'])->assertUnauthorized();
        $this->refresh($second, $onSecond['refresh_token'], $resource)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');

        // Idempotent: nothing of the person's is left live.
        $this->assertSame(0, Artisan::call('svc:auth:revoke-connections', ['--apply' => true, 'user_public_id' => $person->public_id]));
        $this->assertSame(['access_tokens' => 0, 'refresh_tokens' => 0, 'authorization_codes' => 0, 'unattributed_refresh_tokens' => 0], json_decode(trim(Artisan::output()), true));

        // The other person's connection to the same client still works.
        Auth::forgetGuards();
        $this->mcpInitialize($neighbour['access_token'])->assertOk();
        $this->refresh($first, $neighbour['refresh_token'], $resource)->assertOk();
    }

    /** A checked code cannot outwait an operator's durable client barrier. */
    public function test_an_in_flight_code_exchange_is_refused_without_a_revocation_window(): void
    {
        $person = User::factory()->create();
        $client = $this->registerClient();
        $resource = OAuthResourceIndicator::resource(self::MCP);
        $verifier = $this->verifier();
        $code = $this->authorize($person, $client, $verifier);
        $this->pauseCodeFor(function () use ($person, $client): void {
            $this->assertSame(0, Artisan::call('svc:auth:revoke-connections', ['--apply' => true, 'user_public_id' => $person->public_id, '--client' => strtoupper($client)]));
            $this->travel(1)->days();
        });
        $this->exchangeCode($client, $code, $verifier, $resource)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(0, Passport::token()->newQuery()->count());
        $this->assertSame(0, Passport::refreshToken()->newQuery()->count());
        $this->travelBack();
        $verifier = $this->verifier();
        $fresh = $this->exchangeCode($client, $this->authorize($person, $client, $verifier), $verifier, $resource)->assertOk()->json();
        Auth::forgetGuards();
        $this->mcpInitialize($fresh['access_token'])->assertOk();
    }

    /**
     * A refresh token from before refresh tokens recorded an owner, whose
     * access token is gone, cannot be tied to anyone: it is counted on every
     * run and revoked, for everyone, only when asked.
     */
    public function test_unattributed_refresh_tokens_are_reported_and_revoked_only_on_request(): void
    {
        $person = User::factory()->create();
        $clientId = $this->registerClient();
        $resource = OAuthResourceIndicator::resource(self::MCP);
        $verifier = $this->verifier();
        $legacy = $this->exchangeCode($clientId, $this->authorize($person, $clientId, $verifier), $verifier, $resource)->assertOk()->json();
        $accessId = OAuthResourceIndicator::tokenClaims($legacy['access_token'])['jti'];
        Passport::refreshToken()->newQuery()->where('access_token_id', $accessId)->update(['provider_user_id' => null, 'client_id' => null]);
        Passport::token()->newQuery()->whereKey($accessId)->delete();
        $stranger = User::factory()->create();

        $this->assertSame(0, Artisan::call('svc:auth:revoke-connections', ['--apply' => true, 'user_public_id' => $stranger->public_id]));
        $this->assertSame(['access_tokens' => 0, 'refresh_tokens' => 0, 'authorization_codes' => 0, 'unattributed_refresh_tokens' => 1], json_decode(trim(Artisan::output()), true));
        $this->assertFalse((bool) Passport::refreshToken()->newQuery()->where('access_token_id', $accessId)->value('revoked'));

        // No fence can name an unattributed token's owner, so issuance must be off first.
        $this->assertSame(1, Artisan::call('svc:auth:revoke-connections', ['--apply' => true, 'user_public_id' => $stranger->public_id, '--unattributed' => true]));
        $this->assertFalse((bool) Passport::refreshToken()->newQuery()->where('access_token_id', $accessId)->value('revoked'));
        $this->expectsRefusal(static fn () => app(CredentialRevoker::class)->revokeUnattributedRefreshTokens('test'));

        config(['bherila-auth.oauth_server.enabled' => false]);
        $this->assertSame(0, Artisan::call('svc:auth:revoke-connections', ['--apply' => true, 'user_public_id' => $stranger->public_id, '--unattributed' => true]));
        $this->assertSame(['access_tokens' => 0, 'refresh_tokens' => 0, 'authorization_codes' => 0, 'unattributed_refresh_tokens_revoked' => 1, 'unattributed_refresh_tokens' => 0], json_decode(trim(Artisan::output()), true));
        config(['bherila-auth.oauth_server.enabled' => true]);
        $this->refresh($clientId, $legacy['refresh_token'], $resource)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
    }

    /** Scheduled 31-day retention and the durable guard survive each other. */
    public function test_the_scheduled_purge_leaves_revocation_and_its_lineage_guard_intact(): void
    {
        $person = User::factory()->create();
        $client = $this->registerClient();
        $resource = OAuthResourceIndicator::resource(self::MCP);
        $verifier = $this->verifier();
        $legacy = $this->exchangeCode($client, $this->authorize($person, $client, $verifier), $verifier, $resource)->assertOk()->json();
        $legacyId = OAuthResourceIndicator::tokenClaims($legacy['access_token'])['jti'];
        Passport::token()->newQuery()->whereKey($legacyId)->update(['expires_at' => now()->subDays(29)]);
        Passport::refreshToken()->newQuery()->where('access_token_id', $legacyId)->update(['provider_user_id' => null, 'client_id' => null, 'expires_at' => now()->addDay()]);
        $verifier = $this->verifier();
        $code = $this->authorize($person, $client, $verifier);
        $this->assertSame(0, Artisan::call('passport:purge --expired --hours=744'));
        $this->assertTrue(Passport::token()->newQuery()->whereKey($legacyId)->exists());
        $this->assertSame(0, app(CredentialRevoker::class)->unattributedRefreshTokens());
        $this->pauseCodeFor(function () use ($person): void {
            $this->assertSame(0, Artisan::call('svc:auth:revoke-connections', ['--apply' => true, 'user_public_id' => $person->public_id]));
            $this->assertSame(['access_tokens' => 1, 'refresh_tokens' => 1, 'authorization_codes' => 1, 'unattributed_refresh_tokens' => 0], json_decode(trim(Artisan::output()), true));
            $this->assertSame(0, Artisan::call('passport:purge --expired --hours=744'));
            $this->travel(1)->days();
        });
        $this->exchangeCode($client, $code, $verifier, $resource)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->refresh($client, $legacy['refresh_token'], $resource)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(0, DB::table('oauth_credential_lineages')->where('revoked', false)->count());
        $this->assertSame(1, Passport::token()->newQuery()->count());
    }

    /**
     * Each legacy refresh token takes its own parent's owner and provider
     * stamp, as the repository writes them; an owner already recorded is never
     * overwritten, and an orphan's is never guessed.
     */
    public function test_the_owner_backfill_gives_each_legacy_refresh_token_its_own_parent_s_owner_and_stamp(): void
    {
        $clientId = $this->registerClient();
        $legacy = function (int $userId, string $subject, int $generation, ?string $recorded = null) use ($clientId): string {
            $accessId = Str::random(80);
            Passport::token()->forceFill([
                'id' => $accessId, 'user_id' => $userId, 'client_id' => $clientId, 'scopes' => [], 'revoked' => false,
                'expires_at' => now()->addHour(), 'provider_subject' => $subject, 'provider_generation' => $generation,
            ])->saveOrFail();
            $refreshId = Str::random(80);
            Passport::refreshToken()->forceFill([
                'id' => $refreshId, 'access_token_id' => $accessId, 'revoked' => false, 'expires_at' => now()->addDay(),
                'provider_user_id' => $recorded,
            ])->saveOrFail();

            return $refreshId;
        };
        $first = User::factory()->create();
        $second = User::factory()->create();
        $firstRefresh = $legacy($first->id, 'subject-first', 3);
        $secondRefresh = $legacy($second->id, 'subject-second', 7);
        $kept = $legacy($first->id, 'subject-kept', 9, 'already-recorded');
        $orphan = Str::random(80);
        Passport::refreshToken()->forceFill(['id' => $orphan, 'access_token_id' => Str::random(80), 'revoked' => false, 'expires_at' => now()->addDay()])->saveOrFail();

        (require database_path('migrations/2026_10_18_120000_backfill_oauth_refresh_token_owners.php'))->up();

        $row = static fn (string $id): array => array_map(
            static fn (mixed $value): ?string => $value === null ? null : (string) $value,
            Passport::refreshToken()->newQuery()->whereKey($id)->firstOrFail(['provider_user_id', 'provider_subject', 'provider_generation'])->getAttributes(),
        );
        $this->assertSame(['provider_user_id' => (string) $first->id, 'provider_subject' => 'subject-first', 'provider_generation' => '3'], $row($firstRefresh));
        $this->assertSame(['provider_user_id' => (string) $second->id, 'provider_subject' => 'subject-second', 'provider_generation' => '7'], $row($secondRefresh));
        $this->assertSame(['provider_user_id' => 'already-recorded', 'provider_subject' => null, 'provider_generation' => null], $row($kept));
        $this->assertSame(['provider_user_id' => null, 'provider_subject' => null, 'provider_generation' => null], $row($orphan));
    }

    public function test_self_revocation_refuses_an_already_validated_refresh_even_if_its_access_row_is_revoked(): void
    {
        $person = User::factory()->create();
        $client = $this->registerClient();
        $resource = OAuthResourceIndicator::resource(self::MCP);
        $verifier = $this->verifier();
        $tokens = $this->exchangeCode($client, $this->authorize($person, $client, $verifier), $verifier, $resource)->assertOk()->json();
        $id = OAuthResourceIndicator::tokenClaims($tokens['access_token'])['jti'];
        $this->pauseRefreshFor(function () use ($person, $id): void {
            Passport::token()->newQuery()->whereKey($id)->update(['revoked' => true]);
            $revoked = app(CredentialRevoker::class)->revoke(AgentCredentialSelection::token($person, $id), 'agent');
            $this->assertSame(0, $revoked->accessTokens());
            $this->travel(1)->days();
        });
        $this->refresh($client, $tokens['refresh_token'], $resource)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(1, Passport::token()->newQuery()->count());
        $this->assertSame(0, Passport::token()->newQuery()->where('revoked', false)->count());
    }

    /**
     * A refresh token that records its owner but not its client, whose access
     * token is gone, may be any of the owner's clients: a client-scoped
     * revocation takes it rather than miss it, and never another person's.
     */
    public function test_a_client_scoped_revocation_takes_the_owner_s_orphans_of_unknown_client(): void
    {
        $person = User::factory()->create();
        $stranger = User::factory()->create();
        $clientId = $this->registerClient();
        $resource = OAuthResourceIndicator::resource(self::MCP);
        $orphan = function (User $user) use ($clientId, $resource): string {
            $verifier = $this->verifier();
            $tokens = $this->exchangeCode($clientId, $this->authorize($user, $clientId, $verifier), $verifier, $resource)->assertOk()->json();
            $accessId = OAuthResourceIndicator::tokenClaims($tokens['access_token'])['jti'];
            Passport::refreshToken()->newQuery()->where('access_token_id', $accessId)->update(['client_id' => null]);
            Passport::token()->newQuery()->whereKey($accessId)->delete();

            return $accessId;
        };
        $mine = $orphan($person);
        $theirs = $orphan($stranger);
        $elsewhere = $this->registerClient();

        // Upper case, as an operator may paste it.
        $this->assertSame(0, Artisan::call('svc:auth:revoke-connections', ['--apply' => true, 'user_public_id' => $person->public_id, '--client' => strtoupper($elsewhere)]));
        $this->assertSame(['access_tokens' => 0, 'refresh_tokens' => 1, 'authorization_codes' => 0, 'unattributed_refresh_tokens' => 0], json_decode(trim(Artisan::output()), true));
        $this->assertTrue((bool) Passport::refreshToken()->newQuery()->where('access_token_id', $mine)->value('revoked'));
        $this->assertFalse((bool) Passport::refreshToken()->newQuery()->where('access_token_id', $theirs)->value('revoked'));
    }

    public function test_self_revocation_reaches_a_lineage_after_its_access_row_was_purged(): void
    {
        $person = User::factory()->create();
        $client = $this->registerClient();
        $resource = OAuthResourceIndicator::resource(self::MCP);
        $verifier = $this->verifier();
        $tokens = $this->exchangeCode($client, $this->authorize($person, $client, $verifier), $verifier, $resource)->assertOk()->json();
        $id = OAuthResourceIndicator::tokenClaims($tokens['access_token'])['jti'];
        Passport::token()->newQuery()->whereKey($id)->delete();
        $this->assertSame(0, app(CredentialRevoker::class)->revoke(AgentCredentialSelection::token($person, $id), 'agent')->accessTokens());
        $this->travel(1)->days();
        $this->refresh($client, $tokens['refresh_token'], $resource)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(0, Passport::token()->newQuery()->count());
    }

    public function test_self_revocation_refuses_its_paused_refresh_and_preserves_a_same_client_sibling(): void
    {
        $person = User::factory()->create();
        $client = $this->registerClient();
        $resource = OAuthResourceIndicator::resource(self::MCP);
        $verifier = $this->verifier();
        $first = $this->exchangeCode($client, $this->authorize($person, $client, $verifier), $verifier, $resource)->assertOk()->json();
        $verifier = $this->verifier();
        $sibling = $this->exchangeCode($client, $this->authorizeWithoutPrompt($person, $client, $verifier), $verifier, $resource)->assertOk()->json();
        $old = OAuthResourceIndicator::tokenClaims($first['access_token'])['jti'];
        $this->pauseRefreshFor(function () use ($person, $old): void {
            app(CredentialRevoker::class)->revoke(AgentCredentialSelection::token($person, $old), 'agent');
            $this->travel(20)->minutes();
        });
        $this->refresh($client, $first['refresh_token'], $resource)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->travelBack();
        $live = $this->refresh($client, $sibling['refresh_token'], $resource)->assertOk()->json();
        Auth::forgetGuards();
        $this->mcpInitialize($live['access_token'])->assertOk();
    }

    public function test_revocation_between_access_and_refresh_persistence_leaves_no_live_replacement(): void
    {
        $person = User::factory()->create();
        $client = $this->registerClient();
        $resource = OAuthResourceIndicator::resource(self::MCP);
        $verifier = $this->verifier();
        $tokens = $this->exchangeCode($client, $this->authorize($person, $client, $verifier), $verifier, $resource)->assertOk()->json();
        $child = null;
        Event::listen(AccessTokenCreated::class, function (AccessTokenCreated $event) use ($person, &$child): void {
            $child = $event->tokenId;
            app(CredentialRevoker::class)->revoke(AgentCredentialSelection::connections($person), 'test');
        });
        $this->refresh($client, $tokens['refresh_token'], $resource)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->assertNotNull($child);
        $this->assertTrue((bool) Passport::token()->newQuery()->whereKey($child)->value('revoked'));
        $this->assertFalse(Passport::refreshToken()->newQuery()->where('access_token_id', $child)->exists());
    }

    /**
     * A refresh completed - both replacement tokens persisted - between the
     * guard authenticating the old bearer and the self-revocation: the old
     * row is already revoked, and the revocation follows the family to the
     * live successor. Another connection of the same person is untouched.
     */
    public function test_a_self_revocation_reaches_a_successor_a_completed_refresh_created(): void
    {
        $person = User::factory()->create();
        $clientId = $this->registerClient();
        $resource = OAuthResourceIndicator::resource(self::MCP);
        $verifier = $this->verifier();
        $old = $this->exchangeCode($clientId, $this->authorize($person, $clientId, $verifier), $verifier, $resource)->assertOk()->json();
        $verifier = $this->verifier();
        $sibling = $this->exchangeCode($clientId, $this->authorizeWithoutPrompt($person, $clientId, $verifier), $verifier, $resource)->assertOk()->json();
        $oldId = OAuthResourceIndicator::tokenClaims($old['access_token'])['jti'];
        // The guard has already authenticated the old bearer when the refresh completes.
        $principal = AgentPrincipal::query()->findOrFail($person->id)->withAccessToken(new AccessToken(['oauth_access_token_id' => $oldId, 'oauth_client_id' => $clientId]));
        $successor = $this->refresh($clientId, $old['refresh_token'], $resource)->assertOk()->json();
        $this->assertTrue((bool) Passport::token()->newQuery()->whereKey($oldId)->value('revoked'));
        $request = Request::create("/api/v1/connections/{$oldId}", 'DELETE');
        $request->setUserResolver(static fn (): AgentPrincipal => $principal);

        $this->assertSame(204, (new AgentConnectionController)->destroy($request, $oldId, app(CredentialRevoker::class))->getStatusCode());

        Auth::forgetGuards();
        $this->mcpInitialize($successor['access_token'])->assertUnauthorized();
        $this->refresh($clientId, $successor['refresh_token'], $resource)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        Auth::forgetGuards();
        $this->mcpInitialize($sibling['access_token'])->assertOk();
    }

    /** Re-enabling the consumed row models two requests validated before rotation. */
    public function test_self_revocation_ends_every_tracked_branch_and_preserves_another_owner(): void
    {
        $person = User::factory()->create();
        $other = User::factory()->create();
        $client = $this->registerClient();
        $resource = OAuthResourceIndicator::resource(self::MCP);
        $verifier = $this->verifier();
        $first = $this->exchangeCode($client, $this->authorize($person, $client, $verifier), $verifier, $resource)->assertOk()->json();
        $old = OAuthResourceIndicator::tokenClaims($first['access_token'])['jti'];
        $left = $this->refresh($client, $first['refresh_token'], $resource)->assertOk()->json();
        Passport::refreshToken()->newQuery()->where('access_token_id', $old)->update(['revoked' => false]);
        $right = $this->refresh($client, $first['refresh_token'], $resource)->assertOk()->json();
        $grandchild = $this->refresh($client, $right['refresh_token'], $resource)->assertOk()->json();
        $verifier = $this->verifier();
        $theirs = $this->exchangeCode($client, $this->authorize($other, $client, $verifier), $verifier, $resource)->assertOk()->json();
        $revoked = app(CredentialRevoker::class)->revoke(AgentCredentialSelection::token($person, $old), 'agent');
        $this->assertSame(2, $revoked->accessTokens());
        foreach ([$left, $right, $grandchild] as $tokens) {
            $this->assertTrue((bool) Passport::token()->newQuery()->whereKey(OAuthResourceIndicator::tokenClaims($tokens['access_token'])['jti'])->value('revoked'));
        }
        $this->refresh($client, $left['refresh_token'], $resource)->assertBadRequest();
        $this->refresh($client, $grandchild['refresh_token'], $resource)->assertBadRequest();
        $this->refresh($client, $theirs['refresh_token'], $resource)->assertOk();
    }

    public function test_cache_unavailability_does_not_affect_durable_revocation(): void
    {
        $person = User::factory()->create();
        $client = $this->registerClient();
        $resource = OAuthResourceIndicator::resource(self::MCP);
        $verifier = $this->verifier();
        $tokens = $this->exchangeCode($client, $this->authorize($person, $client, $verifier), $verifier, $resource)->assertOk()->json();
        $broken = new class(new ArrayStore) extends CacheRepository
        {
            public function put($key, $value, $ttl = null): bool
            {
                throw new RuntimeException('Synthetic cache outage');
            }
        };
        $this->app->instance(Repository::class, $broken);
        $this->assertSame(0, Artisan::call('svc:auth:revoke-connections', ['--apply' => true, 'user_public_id' => $person->public_id]));
        $this->assertSame(1, json_decode(trim(Artisan::output()), true)['access_tokens']);
        $this->travel(1)->days();
        $this->refresh($client, $tokens['refresh_token'], $resource)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
    }

    public function test_failed_outer_transaction_rolls_back_the_guard_and_row_revocations(): void
    {
        $person = User::factory()->create();
        $client = $this->registerClient();
        $resource = OAuthResourceIndicator::resource(self::MCP);
        $verifier = $this->verifier();
        $tokens = $this->exchangeCode($client, $this->authorize($person, $client, $verifier), $verifier, $resource)->assertOk()->json();
        try {
            DB::transaction(function () use ($person): void {
                app(CredentialRevoker::class)->revoke(AgentCredentialSelection::connections($person), 'test');
                throw new RuntimeException('Synthetic rollback');
            });
        } catch (RuntimeException $error) {
            $this->assertSame('Synthetic rollback', $error->getMessage());
        }
        $this->assertSame(0, DB::table('oauth_credential_lineages')->where('revoked', true)->count());
        $this->refresh($client, $tokens['refresh_token'], $resource)->assertOk();
    }

    public function test_a_purged_parent_does_not_hide_a_revoked_in_flight_refresh_lineage(): void
    {
        $person = User::factory()->create();
        $client = $this->registerClient();
        $resource = OAuthResourceIndicator::resource(self::MCP);
        $verifier = $this->verifier();
        $tokens = $this->exchangeCode($client, $this->authorize($person, $client, $verifier), $verifier, $resource)->assertOk()->json();
        $old = OAuthResourceIndicator::tokenClaims($tokens['access_token'])['jti'];
        $this->pauseRefreshFor(function () use ($person, $old): void {
            Passport::token()->newQuery()->whereKey($old)->delete();
            app(CredentialRevoker::class)->revoke(AgentCredentialSelection::token($person, $old), 'agent');
            $this->travel(1)->days();
        });
        $this->refresh($client, $tokens['refresh_token'], $resource)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(0, Passport::token()->newQuery()->count());
    }

    public function test_purge_between_access_and_refresh_writes_cannot_leave_an_unattributed_child(): void
    {
        $person = User::factory()->create();
        $client = $this->registerClient();
        $resource = OAuthResourceIndicator::resource(self::MCP);
        $verifier = $this->verifier();
        $tokens = $this->exchangeCode($client, $this->authorize($person, $client, $verifier), $verifier, $resource)->assertOk()->json();
        $old = OAuthResourceIndicator::tokenClaims($tokens['access_token'])['jti'];
        $child = null;
        Event::listen(AccessTokenCreated::class, function (AccessTokenCreated $event) use ($person, $old, &$child): void {
            $child = $event->tokenId;
            Passport::token()->newQuery()->whereKey($child)->delete();
            app(CredentialRevoker::class)->revoke(AgentCredentialSelection::token($person, $old), 'test');
        });
        $this->refresh($client, $tokens['refresh_token'], $resource)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->assertNotNull($child);
        $this->assertFalse(Passport::refreshToken()->newQuery()->where('access_token_id', $child)->exists());
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked', false)->count());
    }

    public function test_emergency_revocation_refuses_what_is_not_an_exact_person_or_client(): void
    {
        $person = User::factory()->create();

        $this->assertSame(2, Artisan::call('svc:auth:revoke-connections', ['--apply' => true, 'user_public_id' => (string) $person->id]));
        $this->assertSame(1, Artisan::call('svc:auth:revoke-connections', ['--apply' => true, 'user_public_id' => (string) Str::uuid()]));
        $this->assertSame(2, Artisan::call('svc:auth:revoke-connections', ['--apply' => true, 'user_public_id' => $person->public_id, '--client' => 'not-a-client']));
        $this->assertSame(2, Artisan::call('svc:auth:revoke-connections', ['--apply' => true, 'user_public_id' => $person->public_id, '--client' => '']));
        // A bare --client never widens to every connection.
        $verifier = $this->verifier();
        $clientId = $this->registerClient();
        $kept = $this->exchangeCode($clientId, $this->authorize($person, $clientId, $verifier), $verifier, OAuthResourceIndicator::resource(self::MCP))->assertOk()->json();
        $this->assertSame(2, Artisan::call('svc:auth:revoke-connections', ['--apply' => true, 'user_public_id' => $person->public_id, '--client' => null]));
        $this->assertFalse((bool) Passport::token()->newQuery()->whereKey(OAuthResourceIndicator::tokenClaims($kept['access_token'])['jti'])->value('revoked'));
        $this->assertSame(1, Artisan::call('svc:auth:revoke-connections', ['--apply' => true, 'user_public_id' => $person->public_id, '--client' => (string) Str::uuid()]));
    }

    /**
     * `connections.revoke` ends the calling connection and nothing else: not
     * another of the same person's connections, and not anyone else's.
     */
    public function test_a_connection_can_revoke_only_itself(): void
    {
        $person = User::factory()->create();
        $stranger = User::factory()->create();
        $clientId = $this->registerClient();
        $resource = OAuthResourceIndicator::resource(self::MCP);
        $connect = function (User $user, string $clientId) use ($resource): array {
            $verifier = $this->verifier();

            return $this->exchangeCode($clientId, $this->authorize($user, $clientId, $verifier), $verifier, $resource)->assertOk()->json();
        };
        $caller = $connect($person, $clientId);
        // Consent is asked once per person and client, so the sibling is another client's.
        $sibling = $connect($person, $this->registerClient());
        $theirs = $connect($stranger, $clientId);
        $id = static fn (array $tokens): string => OAuthResourceIndicator::tokenClaims($tokens['access_token'])['jti'];

        foreach ([$id($sibling), $id($theirs)] as $other) {
            Auth::forgetGuards();
            $this->withToken($caller['access_token'])->deleteJson("/api/v1/connections/{$other}")->assertNotFound();
            $this->assertFalse((bool) Passport::token()->newQuery()->whereKey($other)->value('revoked'));
        }
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked', true)->count());

        Auth::forgetGuards();
        $this->withToken($caller['access_token'])->deleteJson("/api/v1/connections/{$id($caller)}")->assertNoContent();
        $this->refresh($clientId, $caller['refresh_token'], $resource)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        Auth::forgetGuards();
        $this->mcpInitialize($sibling['access_token'])->assertOk();
        $this->refresh($clientId, $theirs['refresh_token'], $resource)->assertOk();
    }

    private function expectsRefusal(callable $revoke): void
    {
        try {
            $revoke();
        } catch (RevocationRefused) {
            return;
        }
        $this->fail('The unattributed revocation was not refused while OAuth issuance is on.');
    }

    /** A person who already consented to this client is sent straight back with a code. */
    private function authorizeWithoutPrompt(User $user, string $clientId, string $verifier): string
    {
        $this->actingAs($user, 'web');
        $location = $this->get('/oauth/authorize?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => 'http://127.0.0.1:3210/callback',
            'response_type' => 'code',
            'scope' => implode(' ', [AgentApiScopes::MCP_USE, AgentApiScopes::IDENTITY_READ]),
            'state' => 'oauth-test-state',
            'code_challenge' => $this->base64Url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'resource' => OAuthResourceIndicator::resource(self::MCP),
        ], '', '&', PHP_QUERY_RFC3986))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);
        $this->assertIsString($query['code'] ?? null);

        return $query['code'];
    }

    /** Pause after the package has validated and carried the parent lineage. */
    private function pauseRefreshFor(Closure $pause): void
    {
        $done = false;
        $once = function () use ($pause, &$done): void {
            if (! ($done ?? false)) {
                $done = true;
                $pause();
            }
        };
        $this->app->bind(PassportRefreshTokenRepository::class, fn () => new class(app('events'), $once) extends ResourceRefreshTokenRepository
        {
            public function __construct(Dispatcher $events, private Closure $pause)
            {
                parent::__construct($events);
            }

            protected function isApplicationRefreshTokenRevoked(string $id): bool
            {
                ($this->pause)();

                return false;
            }
        });
        $this->app->forgetInstance(AuthorizationServer::class);
        Route::getRoutes()->getByName('passport.token')?->flushController();
    }

    private function pauseCodeFor(Closure $pause): void
    {
        $done = false;
        $once = function () use ($pause, &$done): void {
            if (! ($done ?? false)) {
                $done = true;
                $pause();
            }
        };
        $this->app->bind(PassportAuthCodeRepository::class, fn () => new class($once) extends ResourceAuthCodeRepository
        {
            public function __construct(private Closure $pause) {}

            protected function isApplicationAuthCodeRevoked(string $id): bool
            {
                ($this->pause)();

                return false;
            }
        });
        $this->app->forgetInstance(AuthorizationServer::class);
        Route::getRoutes()->getByName('passport.token')?->flushController();
    }

    private function registerClient(): string
    {
        return $this->postJson('/oauth/register', [
            'client_name' => 'Lifecycle client',
            'redirect_uris' => ['http://127.0.0.1:3210/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ])->assertCreated()->json('client_id');
    }

    /**
     * An MCP connection by default: `mcp:use` plus an operation scope, for the
     * MCP resource. A REST client asks for operation scopes only, naming the
     * REST resource or (null) nothing at all.
     *
     * @param  list<string>|null  $scopes
     */
    private function authorize(User $user, string $clientId, string $verifier, ?string $resource = self::MCP, ?array $scopes = null): string
    {
        $scopes ??= $resource === self::MCP
            ? [AgentApiScopes::MCP_USE, AgentApiScopes::IDENTITY_READ]
            : [AgentApiScopes::IDENTITY_READ];
        $this->actingAs($user, 'web');
        $response = $this->get('/oauth/authorize?'.http_build_query(array_filter([
            'client_id' => $clientId,
            'redirect_uri' => 'http://127.0.0.1:3210/callback',
            'response_type' => 'code',
            'scope' => implode(' ', $scopes),
            'state' => 'oauth-test-state',
            'code_challenge' => $this->base64Url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'resource' => $resource === null ? null : OAuthResourceIndicator::resource($resource),
        ], static fn (?string $value): bool => $value !== null), '', '&', PHP_QUERY_RFC3986));
        $response->assertOk()->assertSee('Connect Lifecycle client to SVC?');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $authToken = $this->app['session']->get('authToken');
        $this->assertIsString($authToken);

        $approval = $this->post('/oauth/authorize', ['auth_token' => $authToken])->assertRedirect();
        $location = $approval->headers->get('Location');
        $this->assertIsString($location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('oauth-test-state', $query['state'] ?? null);
        $this->assertIsString($query['code'] ?? null);

        return $query['code'];
    }

    private function exchangeCode(string $clientId, string $code, string $verifier, ?string $resource): TestResponse
    {
        $parameters = [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => 'http://127.0.0.1:3210/callback',
            'code' => $code,
            'code_verifier' => $verifier,
        ];
        if ($resource !== null) {
            $parameters['resource'] = $resource;
        }

        return $this->post('/oauth/token', $parameters, ['Accept' => 'application/json']);
    }

    /** @param array<string, string> $extra */
    private function refresh(string $clientId, string $refreshToken, ?string $resource, array $extra = []): TestResponse
    {
        $parameters = [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $refreshToken,
            ...$extra,
        ];
        if ($resource !== null) {
            $parameters['resource'] = $resource;
        }

        return $this->post('/oauth/token', $parameters, ['Accept' => 'application/json']);
    }

    private function mcpInitialize(string $token): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Mcp-Protocol-Version' => '2025-06-18',
        ])->postJson('/api/v1/mcp', $this->initializeMessage());
    }

    /** @return array<string, mixed> */
    private function initializeMessage(): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => [],
                'clientInfo' => ['name' => 'SVC OAuth lifecycle test', 'version' => '1'],
            ],
        ];
    }

    private function verifier(): string
    {
        return $this->base64Url(random_bytes(48));
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function configureSigningKeys(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        $private = '';
        $this->assertTrue(openssl_pkey_export($key, $private));
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);
        config(['passport.private_key' => $private, 'passport.public_key' => $details['key']]);
        $this->app->forgetInstance(AuthorizationServer::class);
        $this->app->forgetInstance(ResourceServer::class);
    }
}
