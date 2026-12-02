<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_agents', function (Blueprint $table): void {
            $table->foreignUuid('server_id')->primary()->constrained('servers')->cascadeOnDelete();

            // Empty until the agent is installed, and after it is revoked.
            $table->uuid('agent_id')->nullable()->unique();
            $table->string('public_key')->nullable();
            $table->string('version')->nullable();
            $table->string('hostname')->nullable();
            $table->string('arch')->nullable();
            $table->timestamp('enrolled_at')->nullable();

            // The latest token, with which an agent can be connected to the server.
            $table->string('token_hash', 64)->nullable()->unique();
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamp('token_used_at')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_agents');
    }
};
