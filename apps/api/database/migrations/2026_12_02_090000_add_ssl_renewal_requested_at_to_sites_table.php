<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Set while a renewal someone asked for is waiting or running, so the result can be
     * followed, also after a reload.
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->timestamp('ssl_renewal_requested_at')->nullable()->after('ssl_checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn('ssl_renewal_requested_at');
        });
    }
};
