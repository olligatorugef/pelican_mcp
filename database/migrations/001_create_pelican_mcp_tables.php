<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_clients', function (Blueprint $table) {
            $table->string('id', 191)->primary(); // client_id (random id, or an https URL for CIMD clients)
            $table->string('name');
            $table->json('redirect_uris');
            $table->string('secret_hash')->nullable();
            $table->string('client_uri', 2048)->nullable();
            $table->string('logo_uri', 2048)->nullable();
            $table->string('registration_type', 16)->default('dynamic'); // dynamic | metadata
            $table->string('registered_ip', 45)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mcp_auth_codes', function (Blueprint $table) {
            $table->string('code_hash', 64)->primary();
            $table->string('client_id', 191);
            $table->unsignedInteger('user_id');
            $table->json('scopes');
            $table->json('server_ids')->nullable();
            $table->string('redirect_uri', 2048);
            $table->string('code_challenge', 128);
            $table->string('resource', 2048)->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('mcp_tokens', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->string('client_id', 191)->nullable(); // null = personal token
            $table->string('name');
            $table->string('token_prefix', 16);
            $table->string('access_token_hash', 64)->unique();
            $table->string('refresh_token_hash', 64)->nullable()->unique();
            $table->json('scopes');
            $table->json('server_ids')->nullable();
            $table->timestamp('access_expires_at')->nullable();
            $table->timestamp('refresh_expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->index(['user_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_tokens');
        Schema::dropIfExists('mcp_auth_codes');
        Schema::dropIfExists('mcp_clients');
    }
};
