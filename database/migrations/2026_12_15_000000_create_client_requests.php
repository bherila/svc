<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client requests, slice 1 (docs/client-requests.md, "Data model").
 *
 * - `client_requests` is the ask: who asked, what for, where it stands. Its
 *   `number` is a per-workspace sequence shown as `REQ-0147`, taken from
 *   `client_request_counters` under that row's lock. Status is a
 *   `RequestStatus` value and moves only through `RequestWorkflow`.
 * - `client_request_comments` is the conversation; `is_internal` comments are
 *   operator notes that never reach the portal.
 * - `client_request_events` is append-only: submission, every status change,
 *   assignment and edits, in the order they happened.
 *
 * Proposals, agreements, files and subcontractor grants arrive in later slices.
 * Every child names its parent through a composite `(workspace_id, ...)` key,
 * so a row can never point into another tenant. Schema only; writes no rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_request_counters', function (Blueprint $table): void {
            $table->foreignId('workspace_id')->primary()->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedInteger('next_number')->default(1);
            $table->timestamps();
        });

        Schema::create('client_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('workspace_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('client_company_id');
            $table->unsignedBigInteger('client_project_id')->nullable();
            $table->unsignedInteger('number');
            $table->string('kind', 20);
            $table->string('status', 20);
            $table->string('priority', 10);
            $table->string('title', 200);
            $table->mediumText('body');
            $table->date('needed_by')->nullable();
            $table->string('budget_band', 20)->nullable();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('requested_by_name');
            $table->foreignId('assignee_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('decline_reason')->nullable();
            $table->timestamp('submitted_at');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('lock_version')->default(1);
            $table->timestamps();
            $table->unique(['workspace_id', 'id'], 'creq_ws_id_unique');
            $table->unique(['workspace_id', 'number'], 'creq_ws_number_unique');
            $table->index(['workspace_id', 'status', 'number'], 'creq_ws_status_idx');
            $table->index(['workspace_id', 'client_company_id', 'status', 'number'], 'creq_company_status_idx');
            $table->foreign(['workspace_id', 'client_company_id'], 'creq_ws_company_fk')->references(['workspace_id', 'id'])->on('client_companies')->restrictOnDelete();
            $table->foreign(['workspace_id', 'client_project_id'], 'creq_ws_project_fk')->references(['workspace_id', 'id'])->on('client_projects')->restrictOnDelete();
        });

        Schema::create('client_request_comments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('workspace_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('client_request_id');
            $table->mediumText('body');
            $table->foreignId('author_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('author_name');
            $table->string('author_side', 10);
            $table->boolean('is_internal')->default(false);
            $table->unsignedBigInteger('lock_version')->default(1);
            $table->timestamps();
            $table->unique(['workspace_id', 'id'], 'creqc_ws_id_unique');
            $table->index(['workspace_id', 'client_request_id', 'id'], 'creqc_request_idx');
            $table->foreign(['workspace_id', 'client_request_id'], 'creqc_ws_request_fk')->references(['workspace_id', 'id'])->on('client_requests')->restrictOnDelete();
        });

        Schema::create('client_request_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('workspace_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('client_request_id');
            $table->string('type', 32);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->string('actor_side', 10);
            $table->string('detail', 255)->nullable();
            $table->boolean('is_internal')->default(false);
            $table->unsignedBigInteger('lock_version')->default(1);
            $table->timestamp('created_at')->nullable();
            $table->unique(['workspace_id', 'id'], 'creqe_ws_id_unique');
            $table->index(['workspace_id', 'client_request_id', 'id'], 'creqe_request_idx');
            $table->foreign(['workspace_id', 'client_request_id'], 'creqe_ws_request_fk')->references(['workspace_id', 'id'])->on('client_requests')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_request_events');
        Schema::dropIfExists('client_request_comments');
        Schema::dropIfExists('client_requests');
        Schema::dropIfExists('client_request_counters');
    }
};
