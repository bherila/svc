<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client requests, slice 3 (docs/client-requests.md, "Where the work goes").
 *
 * A request's current proposal: the draft a contractor started from it, which
 * moves the request to `proposal_sent` when it is sent and to `approved` when
 * it is accepted. Named through a composite `(workspace_id, ...)` key, so a
 * request can never point at another tenant's proposal, and unique, so one
 * proposal answers at most one request. Schema only; writes no rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_requests', function (Blueprint $table): void {
            $table->unsignedBigInteger('client_proposal_id')->nullable()->after('client_project_id');
            $table->unique(['workspace_id', 'client_proposal_id'], 'creq_ws_proposal_unique');
            $table->foreign(['workspace_id', 'client_proposal_id'], 'creq_ws_proposal_fk')->references(['workspace_id', 'id'])->on('client_proposals')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('client_requests', function (Blueprint $table): void {
            // SQLite drops a foreign key by its columns, not its name.
            $table->dropForeign(Schema::getConnection()->getDriverName() === 'sqlite' ? ['workspace_id', 'client_proposal_id'] : 'creq_ws_proposal_fk');
            $table->dropUnique('creq_ws_proposal_unique');
            $table->dropColumn('client_proposal_id');
        });
    }
};
