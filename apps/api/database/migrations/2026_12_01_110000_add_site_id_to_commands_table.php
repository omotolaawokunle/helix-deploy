<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Commands run against a site execute in its current release; site_id records that
     * so a site has its own command history. Server-wide commands leave it null.
     */
    public function up(): void
    {
        Schema::table('commands', function (Blueprint $table): void {
            $table->foreignUuid('site_id')->nullable()->after('server_id')->constrained('sites')->nullOnDelete();
            $table->index(['site_id', 'executed_at']);
        });
    }

    public function down(): void
    {
        Schema::table('commands', function (Blueprint $table): void {
            $table->dropIndex(['site_id', 'executed_at']);
            $table->dropConstrainedForeignId('site_id');
        });
    }
};
