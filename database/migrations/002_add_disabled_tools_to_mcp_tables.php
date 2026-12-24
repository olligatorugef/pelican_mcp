<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tools the user turned off inside a granted scope. Null means every tool of the granted scopes.
        foreach (['mcp_tokens', 'mcp_auth_codes'] as $name) {
            if (!Schema::hasColumn($name, 'disabled_tools')) {
                Schema::table($name, fn (Blueprint $table) => $table->json('disabled_tools')->nullable()->after('server_ids'));
            }
        }
    }

    public function down(): void
    {
        foreach (['mcp_tokens', 'mcp_auth_codes'] as $name) {
            if (Schema::hasColumn($name, 'disabled_tools')) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn('disabled_tools'));
            }
        }
    }
};
