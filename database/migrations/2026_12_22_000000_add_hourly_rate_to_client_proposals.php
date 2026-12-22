<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an hour of time costs on the work a proposal offers (#819), in minor
 * units: optional, and copied to the agreement its acceptance creates. Null is
 * no rate, as on an agreement, never a rate of zero. Schema only; writes no
 * rows, so proposals already written state none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_proposals', function (Blueprint $table): void {
            $table->unsignedBigInteger('hourly_rate_amount')->nullable()->after('currency');
        });
    }

    public function down(): void
    {
        Schema::table('client_proposals', function (Blueprint $table): void {
            $table->dropColumn('hourly_rate_amount');
        });
    }
};
