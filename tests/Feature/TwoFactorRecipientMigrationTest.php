<?php

namespace Tests\Feature;

use BWH\Auth\Models\TwoFactorAttempt;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TwoFactorRecipientMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_upgrade_preserves_old_challenges_without_claiming_mail_destination_evidence(): void
    {
        config(['bherila-auth.two_factor.table' => 'synthetic_two_factor_attempts']);
        Schema::create('synthetic_two_factor_attempts', function (Blueprint $table): void {
            $table->id();
            $table->string('token');
            $table->string('code');
        });
        DB::table('synthetic_two_factor_attempts')->insert([
            ['id' => 1, 'token' => 'synthetic-first-token', 'code' => '123456'],
            ['id' => 2, 'token' => 'synthetic-second-token', 'code' => '654321'],
        ]);
        $migration = require database_path('migrations/2026_11_27_000000_add_recipient_hash_to_two_factor_attempts.php');
        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasColumn('synthetic_two_factor_attempts', 'recipient_hash'));
        $this->assertSame(2, DB::table('synthetic_two_factor_attempts')->count());
        $this->assertSame(['123456', '654321'], DB::table('synthetic_two_factor_attempts')->orderBy('id')->pluck('code')->all());
        $legacy = TwoFactorAttempt::query()->findOrFail(1);
        $this->assertNull($legacy->getAttribute('recipient_hash'));
        $this->assertFalse($legacy->wasMailedTo('first@example.test'));
        DB::table('synthetic_two_factor_attempts')->where('id', 2)->update(['recipient_hash' => hash('sha256', 'second@example.test')]);
        $recorded = TwoFactorAttempt::query()->findOrFail(2);
        $this->assertTrue($recorded->wasMailedTo('second@example.test'));
        $this->assertFalse($recorded->wasMailedTo('first@example.test'));
        $this->assertArrayNotHasKey('recipient_hash', $recorded->toArray());
    }

    public function test_upgrade_is_safe_when_two_factor_tables_are_not_installed(): void
    {
        config(['bherila-auth.two_factor.table' => 'synthetic_uninstalled_attempts']);
        $this->assertFalse(Schema::hasTable('synthetic_uninstalled_attempts'));
        $migration = require database_path('migrations/2026_11_27_000000_add_recipient_hash_to_two_factor_attempts.php');
        $migration->up();
        $this->assertFalse(Schema::hasTable('synthetic_uninstalled_attempts'));
    }
}
