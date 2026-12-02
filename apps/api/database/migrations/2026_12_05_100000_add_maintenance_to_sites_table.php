<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            // What nginx is doing right now.
            $table->boolean('maintenance_enabled')->default(false)->after('status');
            // Message and preview secret in use, a change being applied, the last error.
            $table->json('maintenance')->nullable()->after('maintenance_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn(['maintenance_enabled', 'maintenance']);
        });
    }
};
