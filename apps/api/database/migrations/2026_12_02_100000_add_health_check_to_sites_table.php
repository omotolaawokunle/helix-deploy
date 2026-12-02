<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Off by default: an existing site whose "/" legitimately answers 401 or 404 must
     * not start failing its deploys on upgrade.
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->boolean('health_check_enabled')->default(false)->after('build_assets');
            $table->string('health_check_path')->default('/')->after('health_check_enabled');
            $table->boolean('auto_rollback_enabled')->default(false)->after('health_check_path');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn(['health_check_enabled', 'health_check_path', 'auto_rollback_enabled']);
        });
    }
};
