<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Credentials\CredentialVault;
use App\Modules\Credentials\Models\Credential;
use App\Modules\Databases\Enums\DatabaseOperationType;
use App\Modules\Databases\Enums\DatabaseTaskStatus;
use App\Modules\Databases\Exceptions\DatabaseBusyException;
use App\Modules\Databases\Jobs\DispatchDueBackupsJob;
use App\Modules\Databases\Jobs\RunDatabaseBackupJob;
use App\Modules\Databases\Models\DatabaseBackup;
use App\Modules\Databases\Models\DatabaseBackupSchedule;
use App\Modules\Databases\Models\DatabaseOperation;
use App\Modules\Databases\Models\DatabaseUser;
use App\Modules\Databases\Services\BackupScheduleService;
use App\Modules\Databases\Services\DatabaseTaskService;
use App\Modules\Notifications\Mail\NotificationMail;
use App\Modules\Notifications\Models\NotificationChannel;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use App\Packages\SSH\SSHResult;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

function backupOutput(int $size = 2048): SSHResult
{
    return new SSHResult('backup', 0, "HELIX_BACKUP {$size} ".str_repeat('b', 64)." 4096\n", '', 1.0);
}

function scheduleFor(App\Modules\Servers\Models\Server $server, App\Modules\Databases\Models\BackupDestination $destination, int $keep = 2): DatabaseBackupSchedule
{
    return DatabaseBackupSchedule::query()->create([
        'organization_id' => (string) $server->organization_id,
        'server_id' => (string) $server->getKey(),
        'backup_destination_id' => (string) $destination->getKey(),
        'engine' => DatabaseEngine::POSTGRESQL,
        'database' => 'my_app',
        'cron_expression' => '0 3 * * *',
        'keep_last' => $keep,
        'next_run_at' => now()->subMinute(),
    ]);
}

it('records a backup once the stored file matches what was dumped', function (): void {
    [, $server, , $destination] = databaseFixture();
    $ssh = fakeServerSsh();
    $ssh->addResponse('timeout -k 30 3600 bash -c *', backupOutput());

    $backup = app(DatabaseTaskService::class)->queueBackup($server, DatabaseEngine::POSTGRESQL, 'my_app', $destination)->refresh();

    expect($backup->status)->toBe(DatabaseTaskStatus::SUCCEEDED)
        ->and($backup->size_bytes)->toBe(2048)
        ->and($backup->checksum)->toBe(str_repeat('b', 64))
        ->and($backup->object_key)->toStartWith('helix/executiontest/postgresql/my_app/');

    expect(AuditLog::query()->where('operation', 'database_backup.succeeded')->exists())->toBeTrue();
});

it('fails a backup whose upload is incomplete, and emails about it', function (): void {
    Mail::fake();
    [$organization, $server, , $destination, $storage] = databaseFixture();
    NotificationChannel::query()->create([
        'organization_id' => (string) $organization->getKey(),
        'name' => 'Ops',
        'type' => 'email',
        'config' => ['recipients' => ['ops@example.test']],
        'events' => ['database.backup_failed'],
        'enabled' => true,
    ]);
    $storage->size = 10;
    fakeServerSsh()->addResponse('timeout *', backupOutput());

    $backup = app(DatabaseTaskService::class)->queueBackup($server, DatabaseEngine::POSTGRESQL, 'my_app', $destination)->refresh();

    expect($backup->status)->toBe(DatabaseTaskStatus::FAILED)
        ->and($backup->error)->toContain('10 bytes');
    Mail::assertQueued(NotificationMail::class, fn (NotificationMail $mail): bool => $mail->notification->title === 'Database backup failed: my_app');
});

it('keeps signed links out of stored errors', function (): void {
    [, $server, , $destination] = databaseFixture();
    $url = 'https://s3.example.test/';
    $ssh = fakeServerSsh();
    $service = app(DatabaseTaskService::class);
    Queue::fake();
    $backup = $service->queueBackup($server, DatabaseEngine::POSTGRESQL, 'my_app', $destination);
    $signed = $url.$backup->object_key.'?X-Amz-Signature=sign3d';
    $ssh->addResponse('timeout *', new SSHResult('x', 1, '', "curl: could not reach {$signed}", 1.0));

    app()->call([new RunDatabaseBackupJob((string) $backup->getKey()), 'handle']);

    expect($backup->refresh()->error)->toBe('curl: could not reach ***');
});

it('deletes only the expired backups of the schedule that just succeeded', function (): void {
    [, $server, , $destination, $storage] = databaseFixture();
    $schedule = scheduleFor($server, $destination, keep: 2);
    $oldest = databaseBackup($server, $destination, ['schedule_id' => $schedule->getKey(), 'created_at' => now()->subDays(3)]);
    $newer = databaseBackup($server, $destination, ['schedule_id' => $schedule->getKey(), 'created_at' => now()->subDays(2)]);
    $manual = databaseBackup($server, $destination, ['created_at' => now()->subDays(9)]);
    fakeServerSsh()->addResponse('timeout *', backupOutput());

    app(DatabaseTaskService::class)->queueBackup($server, DatabaseEngine::POSTGRESQL, 'my_app', $destination, $schedule);

    expect($storage->deleted)->toBe([$oldest->object_key])
        ->and(DatabaseBackup::query()->whereKey([$newer->id, $manual->id])->count())->toBe(2)
        ->and(DatabaseBackup::query()->whereKey($oldest->id)->exists())->toBeFalse();
});

it('keeps every good backup while new ones fail', function (): void {
    [, $server, , $destination, $storage] = databaseFixture();
    $schedule = scheduleFor($server, $destination, keep: 1);
    databaseBackup($server, $destination, ['schedule_id' => $schedule->getKey(), 'created_at' => now()->subDays(3)]);
    databaseBackup($server, $destination, ['schedule_id' => $schedule->getKey(), 'created_at' => now()->subDays(2)]);
    fakeServerSsh()->addResponse('timeout *', sshFailure('disk full'));

    app(DatabaseTaskService::class)->queueBackup($server, DatabaseEngine::POSTGRESQL, 'my_app', $destination, $schedule);

    expect($storage->deleted)->toBe([])
        ->and(DatabaseBackup::query()->where('status', 'succeeded')->count())->toBe(2);
});

it('creates a database with its own user and stores the password encrypted', function (): void {
    [$organization, $server] = databaseFixture();
    $ssh = fakeServerSsh();
    $ssh->addResponse('timeout *', sshSuccess(''));

    $operation = app(DatabaseTaskService::class)->queueOperation(
        $server,
        DatabaseEngine::POSTGRESQL,
        DatabaseOperationType::CREATE_DATABASE,
        'shop',
        'shop_user',
    )->refresh();

    $user = DatabaseUser::query()->sole();
    $password = app(CredentialVault::class)->getServerSecret((string) $user->credential_id, $organization);

    expect($operation->status)->toBe(DatabaseTaskStatus::SUCCEEDED)
        ->and($user->username)->toBe('shop_user')
        ->and($password)->toHaveLength(32)
        ->and($ssh->getExecutedCommands()[0])->toContain($password)
        ->and(AuditLog::query()->get()->toJson())->not->toContain($password);
});

it('explains how to allow database commands when sudo refuses them', function (string $refusal): void {
    [, $server] = databaseFixture();
    fakeServerSsh()->addResponse('timeout *', sshFailure($refusal));

    $operation = app(DatabaseTaskService::class)->queueOperation(
        $server,
        DatabaseEngine::POSTGRESQL,
        DatabaseOperationType::CREATE_DATABASE,
        'shop',
    )->refresh();

    expect($operation->error)->toContain('deploy ALL=(postgres) NOPASSWD: ALL');
})->with([
    'sudo: a password is required',
    'Sorry, user deploy is not allowed to execute \'/usr/bin/psql\' as postgres on web1.',
]);

it('forgets the user again when the server refuses, and hides its password', function (): void {
    [, $server] = databaseFixture();
    $credentials = Credential::query()->count();
    fakeServerSsh()->addResponse('timeout *', sshFailure('ERROR: role "shop_user" already exists'));

    $operation = app(DatabaseTaskService::class)->queueOperation(
        $server,
        DatabaseEngine::POSTGRESQL,
        DatabaseOperationType::CREATE_USER,
        'shop',
        'shop_user',
    )->refresh();

    expect($operation->status)->toBe(DatabaseTaskStatus::FAILED)
        ->and($operation->error)->toContain('already exists')
        ->and(DatabaseUser::query()->exists())->toBeFalse()
        ->and(Credential::query()->count())->toBe($credentials);
});

it('does not lose an existing user when the same name is requested again', function (): void {
    [, $server] = databaseFixture();
    fakeServerSsh()->addSequence('timeout *', sshSuccess(''), sshSuccess(''));
    $service = app(DatabaseTaskService::class);
    $create = fn () => $service->queueOperation($server, DatabaseEngine::MYSQL, DatabaseOperationType::CREATE_USER, 'shop', 'shop_user')->refresh();

    expect($create()->status)->toBe(DatabaseTaskStatus::SUCCEEDED)
        ->and($create()->status)->toBe(DatabaseTaskStatus::FAILED)
        ->and(DatabaseUser::query()->count())->toBe(1);
});

it('removes a user and its stored password', function (): void {
    [, $server] = databaseFixture();
    fakeServerSsh()->addSequence('timeout *', sshSuccess(''), sshSuccess(''));
    $service = app(DatabaseTaskService::class);
    $service->queueOperation($server, DatabaseEngine::MYSQL, DatabaseOperationType::CREATE_USER, 'shop', 'shop_user');
    $credentialId = DatabaseUser::query()->sole()->credential_id;

    $service->queueOperation($server, DatabaseEngine::MYSQL, DatabaseOperationType::DROP_USER, null, 'shop_user');

    expect(DatabaseUser::query()->exists())->toBeFalse()
        ->and(Credential::query()->whereKey($credentialId)->exists())->toBeFalse();
});

it('restores over a database and names where the old data went', function (): void {
    [, $server, , $destination] = databaseFixture();
    $backup = databaseBackup($server, $destination);
    $ssh = fakeServerSsh();
    $ssh->addResponse('timeout *', sshSuccess(''));

    $operation = app(DatabaseTaskService::class)->queueOperation(
        $server,
        DatabaseEngine::POSTGRESQL,
        DatabaseOperationType::RESTORE_OVER,
        'my_app',
        backup: $backup,
    )->refresh();

    expect($operation->status)->toBe(DatabaseTaskStatus::SUCCEEDED)
        ->and($operation->kept_as)->toMatch('/^my_app_before_\d{14}$/')
        ->and($ssh->getExecutedCommands()[0])->toContain($operation->kept_as)->toContain((string) $backup->checksum);
});

it('points to the kept copy when a mysql restore is cut off', function (): void {
    [, $server, , $destination] = databaseFixture();
    $backup = databaseBackup($server, $destination, ['engine' => 'mysql']);
    fakeServerSsh()->addResponse('timeout *', new SSHResult('x', 124, '', '', 1.0));

    $operation = app(DatabaseTaskService::class)->queueOperation(
        $server,
        DatabaseEngine::MYSQL,
        DatabaseOperationType::RESTORE_OVER,
        'my_app',
        backup: $backup,
    )->refresh();

    expect($operation->error)->toContain('60 minutes')->toContain((string) $operation->kept_as);
});

it('does not log scheduled work under whoever used the worker last', function (): void {
    [, $server, $admin, $destination] = databaseFixture();
    fakeServerSsh()->addSequence('timeout *', sshSuccess(''), backupOutput());
    $service = app(DatabaseTaskService::class);

    $service->queueOperation($server, DatabaseEngine::MYSQL, DatabaseOperationType::CREATE_DATABASE, 'shop', actorId: (string) $admin->getKey());
    $service->queueBackup($server, DatabaseEngine::POSTGRESQL, 'my_app', $destination, scheduleFor($server, $destination));

    expect(AuditLog::query()->where('operation', 'database.create_database_succeeded')->sole()->actor_id)->toBe((string) $admin->getKey())
        ->and(AuditLog::query()->where('operation', 'database_backup.succeeded')->sole()->actor_id)->toBeNull();
});

it('allows one task per database at a time', function (): void {
    Queue::fake();
    [, $server, , $destination] = databaseFixture();
    $service = app(DatabaseTaskService::class);
    $service->queueBackup($server, DatabaseEngine::POSTGRESQL, 'my_app', $destination);

    expect(fn () => $service->queueOperation($server, DatabaseEngine::POSTGRESQL, DatabaseOperationType::DROP_DATABASE, 'my_app'))
        ->toThrow(DatabaseBusyException::class);

    $service->queueBackup($server, DatabaseEngine::MYSQL, 'my_app', $destination);
    $service->queueBackup($server, DatabaseEngine::POSTGRESQL, 'other', $destination);
    expect(DatabaseBackup::query()->count())->toBe(3);
});

it('runs due schedules once and plans the next run', function (): void {
    Queue::fake();
    [, $server, , $destination] = databaseFixture();
    $schedule = scheduleFor($server, $destination);

    app()->call([new DispatchDueBackupsJob(), 'handle']);
    app()->call([new DispatchDueBackupsJob(), 'handle']);

    Queue::assertPushedOn('backups', RunDatabaseBackupJob::class);
    expect(DatabaseBackup::query()->where('schedule_id', $schedule->getKey())->count())->toBe(1)
        ->and($schedule->refresh()->next_run_at->isFuture())->toBeTrue()
        ->and($schedule->next_run_at->utc()->format('H:i'))->toBe('03:00');
});

it('reports backups nobody ran and frees their database', function (): void {
    [, $server, , $destination] = databaseFixture();
    $waiting = databaseBackup($server, $destination, ['status' => 'pending', 'created_at' => now()->subHours(3)]);
    $hung = databaseBackup($server, $destination, ['status' => 'running', 'database' => 'b', 'started_at' => now()->subHours(2)]);
    $fine = databaseBackup($server, $destination, ['status' => 'running', 'database' => 'c', 'started_at' => now()->subMinutes(30)]);

    app()->call([new DispatchDueBackupsJob(), 'handle']);

    expect($waiting->refresh()->error)->toContain('"backups" queue')
        ->and($hung->refresh()->status)->toBe(DatabaseTaskStatus::FAILED)
        ->and($fine->refresh()->status)->toBe(DatabaseTaskStatus::RUNNING);
});

it('accepts schedules of at most one run an hour', function (): void {
    foreach (['0 3 * * *', '0 * * * *', '30 2 * * 0'] as $allowed) {
        expect(BackupScheduleService::isAllowed($allowed))->toBeTrue($allowed);
    }

    foreach (['* * * * *', '0,30 * * * *', 'nonsense', ''] as $refused) {
        expect(BackupScheduleService::isAllowed($refused))->toBeFalse($refused);
    }
});

it('ignores a task that is already finished', function (): void {
    [, $server, , $destination] = databaseFixture();
    $backup = databaseBackup($server, $destination);

    app()->call([new RunDatabaseBackupJob((string) $backup->getKey()), 'handle']);
    app(DatabaseTaskService::class)->fail($backup, 'too late');

    expect($backup->refresh()->status)->toBe(DatabaseTaskStatus::SUCCEEDED)
        ->and(DatabaseOperation::query()->exists())->toBeFalse();
});
