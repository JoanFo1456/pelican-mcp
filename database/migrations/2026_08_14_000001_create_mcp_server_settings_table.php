<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_server_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->boolean('enabled')->default(false);
            $table->timestamps();

            $table->unique('server_id');
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_server_settings');
    }
};
