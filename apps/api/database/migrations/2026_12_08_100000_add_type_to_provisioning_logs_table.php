<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provisioning_logs', function (Blueprint $table): void {
            // "completed" or "failed" on the last line of a run.
            $table->string('type', 20)->default('output');
        });
    }

    public function down(): void
    {
        Schema::table('provisioning_logs', function (Blueprint $table): void {
            $table->dropColumn('type');
        });
    }
};
