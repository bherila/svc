<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the last look at the transcoder's bucket found for a video on a client
 * request (docs/client-requests.md, "Previews and video"): the first playlist
 * of its rendition, when an error record was found instead, and when it looked.
 *
 * Schema only; writes no rows. All three are a cache of what storage holds, and
 * stay null while video is off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_request_files', function (Blueprint $table): void {
            $table->string('hls_root', 255)->nullable()->after('completed_at');
            $table->timestamp('hls_failed_at')->nullable()->after('hls_root');
            $table->timestamp('hls_checked_at')->nullable()->after('hls_failed_at');
        });
    }

    public function down(): void
    {
        Schema::table('client_request_files', function (Blueprint $table): void {
            $table->dropColumn(['hls_root', 'hls_failed_at', 'hls_checked_at']);
        });
    }
};
