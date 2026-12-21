<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a proposal ends without being accepted (docs/client-requests.md, "Where
 * the work goes"): who declined it and why, and when the workspace withdrew
 * it. `declined_at` and `expired_at` have been there since proposals began.
 * Schema only; writes no rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_proposals', function (Blueprint $table): void {
            $table->timestamp('withdrawn_at')->nullable()->after('expired_at');
            $table->foreignId('declined_by_user_id')->nullable()->after('acceptance_signer_title')->constrained('users')->nullOnDelete();
            $table->string('decline_reason', 1000)->nullable()->after('declined_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('client_proposals', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('declined_by_user_id');
            $table->dropColumn(['withdrawn_at', 'decline_reason']);
        });
    }
};
