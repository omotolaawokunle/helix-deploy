<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A push that arrives while a deployment is running is kept here (newest wins)
     * and deployed once the site is idle, instead of being rejected and lost.
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->json('queued_deploy')->nullable()->after('auto_deploy_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn('queued_deploy');
        });
    }
};
