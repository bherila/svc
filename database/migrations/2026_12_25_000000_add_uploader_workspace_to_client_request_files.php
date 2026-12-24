<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `client_request_files.uploader_workspace_id` names the participant workspace
 * a file was uploaded from, as `client_request_comments.author_workspace_id`
 * does for a comment; null is the host's team or the client. An upload is taken
 * up, finished and dropped only from where it was declared.
 *
 * Schema only; writes no rows. A subcontractor's upload still open when this
 * runs has no workspace recorded, so its files are declared again; finished
 * files are not affected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_request_files', function (Blueprint $table): void {
            $table->unsignedBigInteger('uploader_workspace_id')->nullable()->after('uploaded_by_user_id');
            $table->foreign('uploader_workspace_id', 'crf_uploader_workspace_fk')->references('id')->on('workspaces')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('client_request_files', function (Blueprint $table): void {
            // SQLite drops a foreign key by its columns, not its name.
            $table->dropForeign(Schema::getConnection()->getDriverName() === 'sqlite' ? ['uploader_workspace_id'] : 'crf_uploader_workspace_fk');
            $table->dropColumn('uploader_workspace_id');
        });
    }
};
