<?php

namespace Tests\Feature\AgentApi;

use App\Http\Controllers\Api\V1\AgentConnectionController;
use App\Models\AgentPrincipal;
use App\Models\User;
use App\Services\Credentials\CredentialRevoker;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;
use Tests\TestCase;

final class PassportConnectionIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_oauth_metadata_migration_uses_the_configured_passport_connection(): void
    {
        $this->configurePassportConnection();
        $schema = Schema::connection('passport_test');
        foreach (['oauth_clients', 'oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens'] as $tableName) {
            $schema->create($tableName, static function (Blueprint $table): void {
                $table->string('id')->primary();
            });
        }

        $migration = require database_path('migrations/2026_09_02_000000_add_oauth_server_metadata.php');
        $this->assertSame('passport_test', $migration->getConnection());
        $migration->up();

        $this->assertTrue($schema->hasColumns('oauth_clients', ['dynamically_registered_at', 'last_used_at', 'scopes']));
        $this->assertTrue($schema->hasColumn('oauth_auth_codes', 'resource_uri'));
        $this->assertTrue($schema->hasColumn('oauth_access_tokens', 'resource_uri'));
        $this->assertTrue($schema->hasColumn('oauth_refresh_tokens', 'resource_uri'));
    }

    /**
     * Every migration that touches a Passport table runs on Passport's
     * configured connection, as Passport's own migrations and models do. A
     * migration on the default connection would alter tables Passport never
     * reads, or fail on a database that has none.
     */
    public function test_every_migration_touching_passport_tables_uses_the_passport_connection(): void
    {
        $this->configurePassportConnection();
        $files = array_filter(
            glob(database_path('migrations/*.php')) ?: [],
            static fn (string $file): bool => preg_match("/'oauth_(clients|auth_codes|access_tokens|refresh_tokens|device_codes)'/", (string) file_get_contents($file)) === 1,
        );
        $this->assertGreaterThanOrEqual(8, count($files));

        foreach ($files as $file) {
            $migration = require $file;
            if (basename($file) === '2026_12_05_000000_add_bherila_auth_columns_on_passport_connection.php') {
                // This repair explicitly addresses both connections. The behavior
                // test below keeps remembered-login writes on the application DB.
                $this->assertNull($migration->getConnection());

                continue;
            }
            $this->assertSame('passport_test', $migration->getConnection(), basename($file));
        }
    }

    public function test_package_repair_keeps_passport_columns_and_remembered_logins_on_their_own_connections(): void
    {
        $this->configurePassportConnection();
        $this->createConnectionTables();
        $passport = Schema::connection('passport_test');
        $passport->create('provider_remembered_logins', static function (Blueprint $table): void {
            $table->id();
        });
        Schema::table('provider_remembered_logins', static function (Blueprint $table): void {
            $table->dropColumn('epoch');
        });
        $before = Schema::getColumnListing('oauth_clients');

        $migration = require database_path('migrations/2026_12_05_000000_add_bherila_auth_columns_on_passport_connection.php');
        $migration->up();

        $this->assertTrue($passport->hasColumns('oauth_clients', ['dynamically_registered_at', 'last_used_at', 'scopes']));
        foreach (['oauth_access_tokens', 'oauth_refresh_tokens'] as $table) {
            $this->assertTrue($passport->hasColumns($table, ['resource_uri', 'provider_subject', 'provider_generation', 'provider_epoch']));
        }
        $this->assertTrue($passport->hasColumn('oauth_refresh_tokens', 'provider_user_id'));
        $this->assertSame($before, Schema::getColumnListing('oauth_clients'));
        $this->assertTrue(Schema::hasColumn('provider_remembered_logins', 'epoch'));
        $this->assertFalse($passport->hasColumn('provider_remembered_logins', 'epoch'));
    }

    public function test_oauth_column_migrations_alter_only_the_passport_connection(): void
    {
        $this->configurePassportConnection();
        $this->createConnectionTables();
        $schema = Schema::connection('passport_test');
        $schema->create('oauth_auth_codes', static function (Blueprint $table): void {
            $table->char('id', 80)->primary();
        });
        $before = Schema::getColumnListing('oauth_clients');

        $audiences = require database_path('migrations/2026_08_23_200000_add_oauth_resource_audiences.php');
        $registration = require database_path('migrations/2026_08_23_235000_add_dynamic_registration_metadata_to_oauth_clients.php');
        $identity = require database_path('migrations/2026_10_11_000000_add_provider_identity_to_oauth_credentials.php');
        // Called directly, without the migrator selecting the connection for them.
        $audiences->up();
        $registration->up();
        $identity->up();

        $this->assertTrue($schema->hasColumn('oauth_auth_codes', 'resource_uri'));
        $this->assertTrue($schema->hasColumn('oauth_access_tokens', 'resource_uri'));
        $this->assertTrue($schema->hasColumns('oauth_clients', ['dynamically_registered_at', 'last_used_at']));
        foreach (['oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens'] as $table) {
            $this->assertTrue($schema->hasColumns($table, ['provider_subject', 'provider_generation']), $table);
        }
        $this->assertTrue($schema->hasColumn('oauth_refresh_tokens', 'provider_user_id'));
        $this->assertSame($before, Schema::getColumnListing('oauth_clients'), 'The default connection is untouched.');

        $registration->down();
        $audiences->down();
        $this->assertFalse($schema->hasColumn('oauth_clients', 'dynamically_registered_at'));
        $this->assertFalse($schema->hasColumn('oauth_access_tokens', 'resource_uri'));
        $this->assertSame($before, Schema::getColumnListing('oauth_clients'));
    }

    public function test_connection_revocation_is_atomic_on_the_configured_passport_connection(): void
    {
        $this->configurePassportConnection();
        $this->createConnectionTables();
        $user = User::factory()->create();
        $principal = AgentPrincipal::query()->findOrFail($user->id);
        $clientId = (string) Str::uuid();
        Passport::client()->forceFill([
            'id' => $clientId,
            'name' => 'Passport connection test',
            'secret' => null,
            'provider' => 'agent-principals',
            'redirect_uris' => [],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'revoked' => false,
        ])->saveOrFail();
        $tokenId = Str::random(80);
        Passport::token()->forceFill([
            'id' => $tokenId,
            'user_id' => $user->id,
            'client_id' => $clientId,
            'scopes' => [],
            'revoked' => false,
            'expires_at' => now()->addHour(),
        ])->saveOrFail();
        Passport::refreshToken()->forceFill([
            'id' => Str::random(80),
            'access_token_id' => $tokenId,
            'revoked' => false,
            'expires_at' => now()->addDay(),
        ])->saveOrFail();

        // This fixture creates a separate Passport database by hand. Register
        // its pre-cutover credentials through the real guard migration too.
        $defaultSequences = DB::table('oauth_credential_revocations')->orderBy('scope_key')->pluck('sequence', 'scope_key')->all();
        $defaultLineages = DB::table('oauth_credential_lineages')->count();
        $migration = require database_path('migrations/2026_10_20_230000_create_oauth_credential_lineages.php');
        $this->assertSame('passport_test', $migration->getConnection());
        $migration->up();
        foreach (['oauth_credential_revocations', 'oauth_credential_lineages', 'oauth_credential_members'] as $table) {
            $this->assertTrue(Schema::connection('passport_test')->hasTable($table), $table);
        }

        $refreshUpdateTransactionLevels = [];
        $updates = [];
        DB::listen(static function (QueryExecuted $query) use (&$refreshUpdateTransactionLevels, &$updates): void {
            if ($query->connectionName !== 'passport_test' || ! str_starts_with($query->sql, 'update')) {
                return;
            }
            // Guard metadata is updated in the same transaction; this ordering
            // assertion specifically follows the Passport credential writes.
            if (! str_contains($query->sql, 'oauth_refresh_tokens') && ! str_contains($query->sql, 'oauth_access_tokens')) {
                return;
            }
            $updates[] = str_contains($query->sql, 'oauth_refresh_tokens') ? 'refresh' : 'access';
            if (str_contains($query->sql, 'oauth_refresh_tokens')) {
                $refreshUpdateTransactionLevels[] = $query->connection->transactionLevel();
            }
        });
        $principal->withAccessToken(new AccessToken(['oauth_access_token_id' => $tokenId]));
        $request = Request::create("/api/v1/connections/{$tokenId}", 'DELETE');
        $request->setUserResolver(static fn (): AgentPrincipal => $principal);

        (new AgentConnectionController)->destroy($request, $tokenId, app(CredentialRevoker::class));

        $this->assertSame([1], $refreshUpdateTransactionLevels);
        // The refresh credential first, so the connection cannot mint a replacement.
        $this->assertSame(['refresh', 'access'], $updates);
        $this->assertTrue((bool) Passport::token()->newQuery()->findOrFail($tokenId)->revoked);
        $this->assertTrue((bool) Passport::refreshToken()->newQuery()->where('access_token_id', $tokenId)->sole()->revoked);
        $this->assertTrue((bool) DB::connection('passport_test')->table('oauth_credential_lineages')->sole()->revoked);
        $this->assertSame(2, DB::connection('passport_test')->table('oauth_credential_members')->count());
        $this->assertSame($defaultSequences, DB::table('oauth_credential_revocations')->orderBy('scope_key')->pluck('sequence', 'scope_key')->all());
        $this->assertSame($defaultLineages, DB::table('oauth_credential_lineages')->count());

    }

    private function configurePassportConnection(): void
    {
        config([
            'database.connections.passport_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'passport.connection' => 'passport_test',
        ]);
        DB::purge('passport_test');
    }

    private function createConnectionTables(): void
    {
        $schema = Schema::connection('passport_test');
        $schema->create('oauth_clients', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableMorphs('owner');
            $table->string('name');
            $table->string('secret')->nullable();
            $table->string('provider')->nullable();
            $table->text('redirect_uris');
            $table->text('grant_types');
            $table->boolean('revoked');
            $table->timestamps();
        });
        $schema->create('oauth_access_tokens', static function (Blueprint $table): void {
            $table->char('id', 80)->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->foreignUuid('client_id');
            $table->string('name')->nullable();
            $table->text('scopes')->nullable();
            $table->boolean('revoked');
            $table->timestamps();
            $table->dateTime('expires_at')->nullable();
        });
        $schema->create('oauth_refresh_tokens', static function (Blueprint $table): void {
            $table->char('id', 80)->primary();
            $table->char('access_token_id', 80)->index();
            $table->boolean('revoked');
            $table->dateTime('expires_at')->nullable();
        });
    }
}
