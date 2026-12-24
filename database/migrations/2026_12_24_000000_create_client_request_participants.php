<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subcontractors on client requests (docs/client-requests.md, slice 5).
 *
 * `client_request_participants` is one explicit grant: this request, to the
 * workspace of this participation, and optionally to one person there.
 *
 * - `participation_id` rather than a workspace id: a grant is worth nothing
 *   without the participation it was given under, and a workspace that leaves
 *   and is invited back starts with none of its old grants.
 * - `user_id` cascades. Null means "everyone in that workspace", so nulling it
 *   when the person's account goes would widen the grant.
 * - `grantee_key` is `user_id`, or 0 for the whole workspace: with
 *   `active_marker` (1 while active, null once revoked) it lets a plain unique
 *   key allow one active grant per request, participation and grantee.
 *
 * `client_request_comments.author_workspace_id` names the participant
 * workspace that wrote a comment; null is the host's team or the client.
 *
 * Schema only; writes no rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_request_participants', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique('creqp_public_id_unique');
            $table->foreignId('workspace_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('client_request_id');
            $table->unsignedBigInteger('participation_id');
            $table->foreign('participation_id', 'creqp_participation_fk')->references('id')->on('client_project_participations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('grantee_key')->default(0);
            $table->foreignId('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('granted_at');
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedTinyInteger('active_marker')->nullable();
            $table->timestamps();
            $table->unique(['client_request_id', 'participation_id', 'grantee_key', 'active_marker'], 'creqp_one_active_unique');
            $table->index(['workspace_id', 'client_request_id'], 'creqp_request_idx');
            $table->index(['participation_id', 'active_marker'], 'creqp_participation_idx');
            $table->foreign(['workspace_id', 'client_request_id'], 'creqp_ws_request_fk')->references(['workspace_id', 'id'])->on('client_requests')->restrictOnDelete();
        });

        Schema::table('client_request_comments', function (Blueprint $table): void {
            $table->unsignedBigInteger('author_workspace_id')->nullable()->after('author_side');
            $table->foreign('author_workspace_id', 'creqc_author_workspace_fk')->references('id')->on('workspaces')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('client_request_comments', function (Blueprint $table): void {
            // SQLite drops a foreign key by its columns, not its name.
            $table->dropForeign(Schema::getConnection()->getDriverName() === 'sqlite' ? ['author_workspace_id'] : 'creqc_author_workspace_fk');
            $table->dropColumn('author_workspace_id');
        });
        Schema::dropIfExists('client_request_participants');
    }
};
