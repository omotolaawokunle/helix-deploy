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
            // What the site is called on the server (files, nginx, services, certificate).
            // Null means its domain; fixed the first time the domain changes.
            $table->string('system_name')->nullable()->after('domain');
            $table->json('redirect_domains')->nullable()->after('aliases');
            $table->json('redirects')->nullable()->after('redirect_domains');
            // A requested change until it is live on the server, or why it failed.
            $table->json('domain_update')->nullable()->after('redirects');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn(['system_name', 'redirect_domains', 'redirects', 'domain_update']);
        });
    }
};
