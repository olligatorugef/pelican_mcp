<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_tokens', function (Blueprint $table) {
            // The refresh token replaced by the last rotation: presenting it again means it leaked.
            $table->string('previous_refresh_token_hash', 64)->nullable()->index()->after('refresh_token_hash');
            $table->timestamp('refreshed_at')->nullable()->after('refresh_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('mcp_tokens', function (Blueprint $table) {
            $table->dropIndex(['previous_refresh_token_hash']);
            $table->dropColumn(['previous_refresh_token_hash', 'refreshed_at']);
        });
    }
};
