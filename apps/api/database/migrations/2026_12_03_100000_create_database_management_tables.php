<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_destinations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations');
            $table->string('name');
            $table->string('endpoint')->nullable();
            $table->string('region');
            $table->string('bucket');
            $table->string('prefix')->default('');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('organization_id');
        });

        Schema::create('database_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations');
            $table->foreignUuid('server_id')->constrained('servers')->cascadeOnDelete();
            $table->foreignUuid('credential_id')->nullable()->constrained('credentials')->nullOnDelete();
            $table->string('engine');
            $table->string('username');
            $table->string('database');
            $table->timestamps();

            $table->unique(['server_id', 'engine', 'username']);
        });

        Schema::create('database_backup_schedules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations');
            $table->foreignUuid('server_id')->constrained('servers')->cascadeOnDelete();
            $table->foreignUuid('backup_destination_id')->constrained('backup_destinations');
            $table->string('engine');
            $table->string('database');
            $table->string('cron_expression');
            $table->unsignedSmallInteger('keep_last');
            $table->boolean('enabled')->default(true);
            $table->timestamp('next_run_at')->nullable();
            $table->timestamps();

            $table->index(['enabled', 'next_run_at']);
        });

        // Backups outlive their server: a lost server is when they matter most.
        Schema::create('database_backups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations');
            $table->foreignUuid('server_id')->nullable()->constrained('servers')->nullOnDelete();
            $table->string('server_name');
            $table->foreignUuid('backup_destination_id')->constrained('backup_destinations');
            $table->foreignUuid('schedule_id')->nullable()->constrained('database_backup_schedules')->nullOnDelete();
            $table->string('engine');
            $table->string('database');
            $table->string('status');
            $table->string('object_key', 1024);
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedBigInteger('database_size_bytes')->nullable();
            $table->string('checksum', 64)->nullable();
            $table->text('error')->nullable();
            $table->foreignUuid('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'created_at']);
            $table->index(['server_id', 'created_at']);
            $table->index('status');
        });

        Schema::create('database_operations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations');
            $table->foreignUuid('server_id')->constrained('servers')->cascadeOnDelete();
            $table->foreignUuid('database_backup_id')->nullable()->constrained('database_backups')->nullOnDelete();
            $table->string('engine');
            $table->string('type');
            $table->string('database')->nullable();
            $table->string('username')->nullable();
            $table->string('kept_as')->nullable();
            $table->string('status');
            $table->text('error')->nullable();
            $table->foreignUuid('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['server_id', 'created_at']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_operations');
        Schema::dropIfExists('database_backups');
        Schema::dropIfExists('database_backup_schedules');
        Schema::dropIfExists('database_users');
        Schema::dropIfExists('backup_destinations');
    }
};
