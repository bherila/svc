<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Files attached to client requests (docs/client-requests.md, "Files"). One row per
 * object; bytes live on the `svc_request_files` disk under an opaque key and move
 * through signed URLs. Client-supplied names and paths, and a multipart upload id,
 * are stored encrypted (`text`); nothing in an object key comes from the client.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_request_upload_batches', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('workspace_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('client_request_id');
            // The folder the client picked, or null for a multi-select. Encrypted.
            $table->text('root_name')->nullable();
            // Declared up front, so count and quota are checked before a byte moves.
            $table->unsignedInteger('file_count');
            $table->unsignedBigInteger('total_bytes');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('lock_version')->default(1);
            $table->timestamps();

            $table->unique(['workspace_id', 'id'], 'crub_ws_id_unique');
            $table->index(['workspace_id', 'client_request_id'], 'crub_ws_request_idx');
            $table->foreign(['workspace_id', 'client_request_id'], 'crub_ws_request_fk')
                ->references(['workspace_id', 'id'])->on('client_requests')->restrictOnDelete();
        });

        Schema::create('client_request_files', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('workspace_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('client_request_id');
            // The comment the file was attached to; a file on an internal comment is the workspace's only.
            $table->unsignedBigInteger('client_request_comment_id')->nullable();
            $table->unsignedBigInteger('upload_batch_id');
            // Normalised by RelativePathNormalizer, then encrypted. Display data only.
            $table->text('relative_path');
            $table->text('display_name');
            $table->string('media_type', 255);
            $table->unsignedBigInteger('bytes');
            $table->string('object_key', 512)->unique();
            $table->string('etag', 255)->nullable();
            $table->char('sha256', 64)->nullable();
            // pending | uploading | available | failed | deleted (ClientRequestFile::STATE_*).
            $table->string('state', 16)->default('pending');
            $table->text('multipart_upload_id')->nullable();
            $table->unsignedBigInteger('part_size')->nullable();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('lock_version')->default(1);
            $table->timestamps();

            $table->unique(['workspace_id', 'id'], 'crf_ws_id_unique');
            $table->index(['workspace_id', 'client_request_id', 'state'], 'crf_ws_request_state_idx');
            $table->index(['state', 'created_at'], 'crf_state_created_idx');
            // Every parent lives in the file's own workspace (TenantReferenceInventory).
            $table->foreign(['workspace_id', 'client_request_id'], 'crf_ws_request_fk')
                ->references(['workspace_id', 'id'])->on('client_requests')->restrictOnDelete();
            $table->foreign(['workspace_id', 'client_request_comment_id'], 'crf_ws_comment_fk')
                ->references(['workspace_id', 'id'])->on('client_request_comments')->restrictOnDelete();
            $table->foreign(['workspace_id', 'upload_batch_id'], 'crf_ws_batch_fk')
                ->references(['workspace_id', 'id'])->on('client_request_upload_batches')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_request_files');
        Schema::dropIfExists('client_request_upload_batches');
    }
};
