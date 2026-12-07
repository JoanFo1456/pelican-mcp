<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_oauth_clients', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 64)->unique();
            $table->string('name', 191);
            $table->json('redirect_uris');
            $table->string('registered_ip', 45)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index(['registered_ip', 'last_used_at']);
        });

        Schema::table('mcp_keys', function (Blueprint $table) {
            $table->foreignId('oauth_client_id')->nullable()->after('user_id')->constrained('mcp_oauth_clients')->cascadeOnDelete();
            $table->string('refresh_token', 128)->nullable()->after('token');
            $table->string('previous_refresh_token', 128)->nullable()->after('refresh_token');
            $table->timestamp('token_expires_at')->nullable()->after('expires_at');
        });

        Schema::create('mcp_oauth_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 128)->unique();
            $table->foreignId('oauth_client_id')->constrained('mcp_oauth_clients')->cascadeOnDelete();
            $table->unsignedInteger('server_id');
            $table->unsignedInteger('user_id');
            $table->foreignId('key_id')->nullable()->constrained('mcp_keys')->nullOnDelete();
            $table->json('scopes');
            $table->text('redirect_uri');
            $table->string('code_challenge', 128);
            $table->string('resource')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_oauth_codes');

        Schema::table('mcp_keys', function (Blueprint $table) {
            $table->dropConstrainedForeignId('oauth_client_id');
            $table->dropColumn(['refresh_token', 'previous_refresh_token', 'token_expires_at']);
        });

        Schema::dropIfExists('mcp_oauth_clients');
    }
};
