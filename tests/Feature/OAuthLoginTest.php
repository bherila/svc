<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use BWH\Auth\Contracts\AuthUserPolicy;
use BWH\Auth\OAuth\AuthenticationRequirement;
use BWH\Auth\OAuth\ProviderApplications;
use BWH\Auth\OAuth\Session\AuthenticationContext;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OAuthLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['bherila-auth.oauth_client' => [
            'provider' => 'test-provider',
            'base_url' => 'https://identity.example.test',
            'client_id' => 'svc-client',
            'client_secret' => 'secret',
            'redirect_uri' => 'https://svc.example.test/oauth/callback',
            'scope' => 'identity:read',
            'authorize_path' => '/oauth/authorize',
            'token_path' => '/oauth/token',
            'identity_path' => '/api/oauth/user',
            // This application's own config does not restate `oauth_client`, so it inherits
            // the package's paths. This setUp *does* restate it, and `mergeConfigFrom` is a
            // shallow merge, so an omitted key here would be blank rather than inherited and
            // `endSessionUrl()` would abort 503.
            'end_session_path' => '/oauth/end-session',
            'application_launcher_path' => '/applications',
        ]]);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function browserSignOutRequests(): array
    {
        return [
            'HTML form' => [[]],
            'XHTML preferred with HTML accepted' => [[
                'Accept' => 'application/xhtml+xml,text/html;q=0.9',
                'Sec-Fetch-Mode' => 'navigate',
                'Sec-Fetch-Dest' => 'document',
            ]],
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('browserSignOutRequests')]
    public function test_signing_out_ends_the_session_at_the_provider(array $headers): void
    {
        $user = User::factory()->create();

        // Ending only the local session leaves the provider still recognising this person,
        // so the next protected page hands them straight back with no prompt.
        $destination = 'https://identity.example.test/oauth/end-session?client_id=svc-client'
            .'&post_logout_redirect_uri='.urlencode(url('/'));
        $response = $this->actingAs($user)->post('/logout', [], $headers);

        $response->assertOk()
            ->assertHeaderMissing('Location')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('<meta http-equiv="refresh" content="0;url='.e($destination).'">', false)
            ->assertSee('href="'.e($destination).'"', false);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $this->assertGuest();
    }

    /** @return array<string, array{array<string, string>}> */
    public static function redirectSignOutRequests(): array
    {
        return [
            'AJAX' => [['Accept' => 'text/html', 'X-Requested-With' => 'XMLHttpRequest']],
            'JSON preferred' => [['Accept' => 'application/json,text/html;q=0.9']],
            'wildcard' => [['Accept' => '*/*']],
            'XHTML without HTML' => [['Accept' => 'application/xhtml+xml,*/*;q=0.8']],
            'HTML refused' => [['Accept' => 'application/xhtml+xml,text/html;q=0']],
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('redirectSignOutRequests')]
    public function test_sign_out_keeps_the_redirect_for_clients_without_an_html_navigation(array $headers): void
    {
        $this->actingAs(User::factory()->create())->post('/logout', [], $headers)
            ->assertRedirect('https://identity.example.test/oauth/end-session?client_id=svc-client'
                .'&post_logout_redirect_uri='.urlencode(url('/')));

        $this->assertGuest();
    }

    public function test_an_inertia_sign_out_navigates_the_browser_to_the_provider(): void
    {
        $user = User::factory()->create();

        // The account menu posts through Inertia, an XHR, which cannot follow a
        // redirect to another origin: a plain 302 here ended the session while
        // the page stayed where it was. A 409 with X-Inertia-Location is what
        // makes the Inertia client do a full navigation.
        $this->actingAs($user)
            ->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
            ->post('/logout')
            ->assertStatus(409)
            ->assertHeader(
                'X-Inertia-Location',
                'https://identity.example.test/oauth/end-session?client_id=svc-client'
                    .'&post_logout_redirect_uri='.urlencode(url('/')),
            )
            ->assertHeaderMissing('Location');

        $this->assertGuest();
    }

    public function test_an_inertia_sign_out_with_no_provider_navigates_home(): void
    {
        config(['bherila-auth.oauth_client.client_id' => '']);

        $this->actingAs(User::factory()->create())
            ->withHeaders(['X-Inertia' => 'true'])
            ->post('/logout')
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', route('home'));

        $this->assertGuest();
    }

    public function test_an_expired_session_can_still_sign_out_at_the_provider(): void
    {
        $endSession = 'https://identity.example.test/oauth/end-session?client_id=svc-client'
            .'&post_logout_redirect_uri='.urlencode(url('/'));

        // A page left open past its session still shows the menu. Behind `auth`
        // the click was sent to sign in, which the provider answers by signing
        // the person straight back in - the opposite of what they asked for.
        $this->post('/logout')->assertOk()->assertSee('0;url='.$endSession);
        $this->withHeaders(['X-Inertia' => 'true'])
            ->post('/logout')
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', $endSession);

        $this->assertGuest();
    }

    public function test_an_expired_session_sign_out_passes_request_forgery_checks_from_this_origin(): void
    {
        // Laravel skips request-forgery checks under PHPUnit, so the test above
        // cannot see them. Enforce them here: an expired session has no token
        // left to send, and what lets its sign-out through is the browser's
        // Sec-Fetch-Site header, which a cross-site form cannot forge.
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });

        $this->withHeaders(['X-Inertia' => 'true', 'Sec-Fetch-Site' => 'same-origin'])
            ->post('/logout')
            ->assertStatus(409)
            ->assertHeader(
                'X-Inertia-Location',
                'https://identity.example.test/oauth/end-session?client_id=svc-client'
                    .'&post_logout_redirect_uri='.urlencode(url('/')),
            );

        $this->withHeaders(['X-Inertia' => 'true', 'Sec-Fetch-Site' => 'cross-site'])
            ->post('/logout')
            ->assertStatus(419);
    }

    public function test_provider_identity_enforcement_skips_the_sign_out_route(): void
    {
        // Enforcement skips routes by name, so renaming the route would quietly
        // put sign-out behind a provider check that fails during an outage.
        $route = app('router')->getRoutes()->getByName('logout');

        $this->assertNotNull($route);
        $this->assertSame('logout', $route->uri());
        $this->assertSame(['POST'], $route->methods());
        $this->assertContains('logout', config('bherila-auth.provider_identity.except_routes'));
        $this->assertNotContains('auth', $route->gatherMiddleware());
    }

    public function test_signing_out_stays_local_when_no_provider_is_configured(): void
    {
        config(['bherila-auth.oauth_client.client_id' => '']);

        $user = User::factory()->create();

        // Handing off to a provider that was never configured aborts 503, which would make
        // signing out fail outright — worse than signing out only locally.
        $this->actingAs($user)->post('/logout')->assertRedirect(route('home'));
        $this->assertGuest();
    }

    public function test_the_application_list_is_shared_with_the_page_only_when_signed_in(): void
    {
        $user = User::factory()->create();
        $apps = [['key' => 'phr', 'name' => 'Health', 'url' => 'https://phr.example.test']];

        $request = Request::create('/');
        $request->setLaravelSession(app('session.store'));
        $request->session()->put(ProviderApplications::SESSION_KEY, $apps);
        $request->setUserResolver(fn () => $user);

        $shared = app(HandleInertiaRequests::class)->share($request);
        $this->assertSame($apps, $shared['applications']);

        // Which applications exist is not public, so an anonymous request is told nothing.
        $request->setUserResolver(fn () => null);
        $this->assertSame([], app(HandleInertiaRequests::class)->share($request)['applications']);
    }

    public function test_redirect_uses_state_and_pkce(): void
    {
        $response = $this->get('/oauth/redirect');

        $response->assertRedirectContains('https://identity.example.test/oauth/authorize?');
        $response->assertSessionHas('oauth.login.state');
        $response->assertSessionHas('oauth.login.code_verifier');

        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('identity:read', $query['scope']);
        $this->assertSame(session('oauth.login.state'), $query['state']);
    }

    public function test_inertia_redirect_uses_an_external_location_response(): void
    {
        $version = app(HandleInertiaRequests::class)->version(Request::create('/oauth/redirect'));

        $response = $this->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => $version,
        ])->get('/oauth/redirect');

        $response->assertStatus(409);
        $response->assertHeader('X-Inertia-Location');
        $response->assertSessionHas('oauth.login.state');
        $response->assertSessionHas('oauth.login.code_verifier');

        $location = (string) $response->headers->get('X-Inertia-Location');

        $this->assertStringStartsWith('https://identity.example.test/oauth/authorize?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(session('oauth.login.state'), $query['state']);
    }

    public function test_a_same_site_return_page_is_kept_through_sign_in_and_a_foreign_one_is_dropped(): void
    {
        $this->get('/oauth/redirect?redirect=/app/somewhere')->assertSessionHas('url.intended');
        $this->flushSession();
        $this->get('/oauth/redirect?redirect=https://evil.example.test/')->assertSessionMissing('url.intended');
    }

    public function test_protected_pages_redirect_guests_to_oauth_login(): void
    {
        $this->get('/app')->assertRedirect('/login');
    }

    public function test_an_app_launch_completes_the_flow_it_started_and_opens_its_intended_home(): void
    {
        $this->get('/oauth/redirect?redirect=/app')->assertRedirect();
        $state = session('oauth.login.state');
        $verifier = session('oauth.login.code_verifier');
        $this->assertIsString($state);
        $this->assertNotSame('', $state);
        $this->assertIsString($verifier);
        Http::fake(function (ClientRequest $request) use ($verifier) {
            if ($request->url() === 'https://identity.example.test/oauth/token') {
                $this->assertSame($verifier, $request['code_verifier']);

                return Http::response(['access_token' => 'synthetic-access-token']);
            }

            return Http::response(['sub' => 'synthetic-launch', 'name' => 'Synthetic User', 'email' => 'synthetic-launch@example.test']);
        });

        $this->get('/oauth/callback?'.http_build_query(['state' => $state, 'code' => 'synthetic-code']))
            ->assertRedirect('/app');

        $this->assertAuthenticated();
        $this->assertNull(session('oauth.login.state'));
        Http::assertSentCount(2);
    }

    public function test_an_already_signed_in_launch_opens_home_without_another_provider_flow(): void
    {
        Http::fake();

        $this->actingAs(User::factory()->create())->get('/oauth/redirect')
            ->assertRedirect(route('workspaces.index'));

        $this->assertNull(session('oauth.login.state'));
        $this->assertNull(session('oauth.login.code_verifier'));
        Http::assertNothingSent();
    }

    public function test_an_explicit_reauthentication_still_starts_a_provider_flow(): void
    {
        $requirement = new AuthenticationRequirement(forceLogin: true, maxAge: 0);
        $response = $this->actingAs(User::factory()->create())
            ->withSession([AuthenticationContext::PENDING_KEY => $requirement->toArray()])
            ->get('/oauth/redirect')->assertRedirect();
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->assertSame('login', $query['prompt'] ?? null);
        $this->assertSame('0', $query['max_age'] ?? null);
        $this->assertSame('S256', $query['code_challenge_method'] ?? null);
        $this->assertNotSame('', session('oauth.login.state'));
        $this->assertNull(session(AuthenticationContext::PENDING_KEY));
    }

    public function test_a_login_policy_refusal_is_not_skipped_by_an_existing_session(): void
    {
        $this->mock(AuthUserPolicy::class)->shouldReceive('canLogin')->andReturnFalse();

        $this->actingAs(User::factory()->create())->get('/oauth/redirect')
            ->assertRedirectContains('https://identity.example.test/oauth/authorize?');

        $this->assertNotSame('', session('oauth.login.state'));
    }

    public function test_a_signed_in_launch_keeps_only_a_same_site_intended_page(): void
    {
        $this->actingAs(User::factory()->create())->get('/oauth/redirect?redirect=/app?from=launcher')
            ->assertRedirect('/app?from=launcher');

        $this->get('/oauth/redirect?redirect=https://untrusted.example.test/')
            ->assertRedirect(route('workspaces.index'));
        $this->assertNull(session('oauth.login.state'));
    }

    public function test_a_callback_missing_state_is_rejected_before_contacting_the_provider(): void
    {
        Http::fake();

        $this->withSession(['oauth.login.state' => 'synthetic-state', 'oauth.login.code_verifier' => str_repeat('v', 64)])
            ->get('/oauth/callback?code=synthetic-code')->assertForbidden();

        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_an_unsolicited_callback_is_rejected_before_contacting_the_provider(): void
    {
        Http::fake();

        $this->get('/oauth/callback?state=unsolicited&code=synthetic-code')->assertForbidden();

        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_sign_out_then_launch_starts_a_new_flow_without_a_local_identity(): void
    {
        $this->actingAs(User::factory()->create())
            ->withSession(['oauth.login.state' => 'old-state', 'oauth.login.code_verifier' => 'old-verifier'])
            ->post('/logout')->assertOk()->assertSee('0;url=https://identity.example.test/oauth/end-session?');
        $this->assertGuest();

        $this->get('/oauth/redirect')->assertRedirectContains('https://identity.example.test/oauth/authorize?');

        $this->assertGuest();
        $this->assertNotSame('old-state', session('oauth.login.state'));
        $this->assertNotSame('old-verifier', session('oauth.login.code_verifier'));
    }

    public function test_callback_provisions_subject_bound_user(): void
    {
        Http::fake([
            'https://identity.example.test/oauth/token' => Http::response(['access_token' => 'access-token']),
            'https://identity.example.test/api/oauth/user' => Http::response([
                'sub' => 'person-123',
                'name' => 'Synthetic User',
                'email' => 'SYNTHETIC@example.test',
            ]),
        ]);

        $response = $this->withSession([
            'oauth.login.state' => 'expected-state',
            'oauth.login.code_verifier' => 'expected-verifier',
        ])->get('/oauth/callback?state=expected-state&code=authorization-code');

        $response->assertRedirect(route('workspaces.index'));
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', [
            'email' => 'synthetic@example.test',
            'oauth_provider' => 'test-provider',
            'oauth_subject' => 'person-123',
        ]);

        Http::assertSentCount(2);
    }

    public function test_callback_rejects_invalid_state(): void
    {
        $this->withSession([
            'oauth.login.state' => 'expected-state',
            'oauth.login.code_verifier' => 'expected-verifier',
        ])->get('/oauth/callback?state=wrong-state&code=authorization-code')->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_callback_does_not_bind_an_existing_email_to_a_new_subject(): void
    {
        User::factory()->create(['email' => 'existing@example.test']);

        Http::fake([
            'https://identity.example.test/oauth/token' => Http::response(['access_token' => 'access-token']),
            'https://identity.example.test/api/oauth/user' => Http::response([
                'sub' => 'attacker-subject',
                'name' => 'Different Identity',
                'email' => 'existing@example.test',
            ]),
        ]);

        $this->withSession([
            'oauth.login.state' => 'expected-state',
            'oauth.login.code_verifier' => 'expected-verifier',
        ])->get('/oauth/callback?state=expected-state&code=authorization-code')->assertConflict();

        $this->assertDatabaseMissing('users', ['oauth_subject' => 'attacker-subject']);
        $this->assertGuest();
    }

    public function test_callback_signs_in_when_the_provider_verified_the_address(): void
    {
        $this->signInWithEmailVerified('person-verified', 'verified@example.test', true)
            ->assertRedirect(route('workspaces.index'));

        $this->assertAuthenticated();
        $this->assertNotNull(User::query()->where('oauth_subject', 'person-verified')->sole()->email_verified_at);
    }

    public function test_callback_accepts_a_string_true_email_verified_claim(): void
    {
        $this->signInWithEmailVerified('person-string-true', 'string-true@example.test', 'TRUE')
            ->assertRedirect(route('workspaces.index'));

        $this->assertAuthenticated();
    }

    public function test_callback_keeps_trusting_the_provider_when_email_verified_is_absent(): void
    {
        $user = User::factory()->create(['email' => 'old-absent@example.test']);
        $user->forceFill(['oauth_provider' => 'test-provider', 'oauth_subject' => 'person-absent'])->save();

        // The provider this deployment uses sends no `email_verified` claim. Its address is
        // trusted as SECURITY.md records, and a returning sign-in still refreshes it.
        $this->signInWithEmailVerified('person-absent', 'new-absent@example.test', null)
            ->assertRedirect(route('workspaces.index'));

        $this->assertAuthenticatedAs($user);
        $this->assertSame('new-absent@example.test', $user->refresh()->email);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unverifiedClaims(): iterable
    {
        yield 'false' => [false];
        yield 'string false' => ['false'];
        yield 'string zero' => ['0'];
        yield 'empty string' => [''];
        yield 'integer zero' => [0];
        yield 'null' => [null];
    }

    #[DataProvider('unverifiedClaims')]
    public function test_callback_does_not_provision_an_account_from_an_unverified_address(mixed $claim): void
    {
        $this->signInWithEmailVerified('person-unverified', 'unverified@example.test', $claim, present: true, json: true)
            ->assertForbidden()
            ->assertSee('has not verified the email address');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['oauth_subject' => 'person-unverified']);
        $this->assertDatabaseMissing('users', ['email' => 'unverified@example.test']);
    }

    public function test_callback_does_not_update_a_linked_account_from_an_unverified_address(): void
    {
        $user = User::factory()->create(['email' => 'kept@example.test', 'name' => 'Kept Name']);
        $user->forceFill(['oauth_provider' => 'test-provider', 'oauth_subject' => 'person-changed'])->save();

        // An address changed at the provider without proof of the mailbox must not reach the
        // account, where it would claim every grant bound to that address.
        $this->signInWithEmailVerified('person-changed', 'claimed@example.test', false, json: true)
            ->assertForbidden();

        $this->assertGuest();
        $user->refresh();
        $this->assertSame('kept@example.test', $user->email);
        $this->assertSame('Kept Name', $user->name);
    }

    public function test_an_unverified_refusal_answers_json_clients_with_the_reason(): void
    {
        $this->signInWithEmailVerified('person-json', 'json@example.test', 'false', json: true)
            ->assertForbidden()
            ->assertJsonPath('message', 'Your identity provider has not verified the email address on your account. Verify it with the provider, then sign in again.');
    }

    public function test_a_browser_admission_denial_returns_to_the_provider_and_clears_cached_applications(): void
    {
        $this->withSession([ProviderApplications::SESSION_KEY => [
            ['key' => 'synthetic-app', 'name' => 'Synthetic Application', 'url' => 'https://app.example.test/oauth/redirect'],
        ]]);

        $this->signInWithEmailVerified('synthetic-browser-denied', 'synthetic-browser-denied@example.test', false)
            ->assertRedirect('https://identity.example.test/applications?access_denied=1')
            ->assertSessionMissing(ProviderApplications::SESSION_KEY);

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['oauth_subject' => 'synthetic-browser-denied']);
    }

    public function test_json_admission_denials_stay_forbidden_even_with_an_inertia_header(): void
    {
        $this->withHeader('X-Inertia', 'true');

        $this->signInWithEmailVerified('synthetic-json-inertia', 'synthetic-json-inertia@example.test', false, json: true)
            ->assertForbidden()
            ->assertHeaderMissing('X-Inertia-Location')
            ->assertJsonPath('message', 'Your identity provider has not verified the email address on your account. Verify it with the provider, then sign in again.');

        $this->assertGuest();
    }

    public function test_an_inertia_admission_denial_leaves_the_app_for_the_provider_launcher(): void
    {
        $this->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html,application/xhtml+xml'])
            ->withSession([ProviderApplications::SESSION_KEY => [
                ['key' => 'synthetic-app', 'name' => 'Synthetic Application', 'url' => 'https://app.example.test/oauth/redirect'],
            ]]);

        $this->signInWithEmailVerified('synthetic-inertia-denied', 'synthetic-inertia-denied@example.test', false)
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', 'https://identity.example.test/applications?access_denied=1')
            ->assertSessionMissing(ProviderApplications::SESSION_KEY);

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['oauth_subject' => 'synthetic-inertia-denied']);
    }

    /**
     * Complete the callback with an identity response carrying `email_verified` as given; a
     * null claim is left out of the response unless `present` says it is sent as null.
     */
    private function signInWithEmailVerified(string $subject, string $email, mixed $claim, bool $present = false, bool $json = false): TestResponse
    {
        $identity = ['sub' => $subject, 'name' => 'Synthetic '.$subject, 'email' => $email];
        if ($claim !== null || $present) {
            $identity['email_verified'] = $claim;
        }

        Http::fake([
            'https://identity.example.test/oauth/token' => Http::response(['access_token' => 'access-token']),
            'https://identity.example.test/api/oauth/user' => Http::response($identity),
        ]);

        $request = $this->withSession([
            'oauth.login.state' => 'expected-state',
            'oauth.login.code_verifier' => 'expected-verifier',
        ]);

        return $json
            ? $request->getJson('/oauth/callback?state=expected-state&code=authorization-code')
            : $request->get('/oauth/callback?state=expected-state&code=authorization-code');
    }
}
