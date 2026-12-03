<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Credentials\Contracts\CredentialVaultInterface;
use App\Modules\Credentials\Models\Credential;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Actions\EnvVarActions\ApplyEnvVarsPullAction;
use App\Modules\Sites\Enums\EnvVarPullStrategy;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\EnvFileManager;
use App\Modules\Sites\Services\EnvVarReferences;
use App\Modules\Sites\Services\EnvVarsPullComparer;
use App\Modules\Sites\Services\SiteDatabaseConnectionResolver;
use App\Packages\Connections\ServerConnectionManager;
use App\Packages\SSH\FakeSSHConnection;
use App\Packages\SSH\SSHResult;
use Dotenv\Dotenv;
use Illuminate\Support\Str;

it('pulls back exactly what it pushed, and Laravel reads the same', function (): void {
    $values = [
        'BACKSLASH' => 'a\\b\\\\',
        'BOTH_QUOTES' => 'it\'s "here"',
        'BREAKS' => "-----BEGIN-----\nA=b\r\n-----END-----\n",
        'DOLLAR' => 'pa$$w\$rd${NOT_A_VARIABLE}$1',
        'EMPTY' => '',
        'HASH' => ' # not a comment ',
        'LITERAL_ESCAPE' => 'a\nb',
        'TAB' => "a\tb",
    ];
    [$site, $organization] = envRoundTripFixture($values);

    $file = app(EnvFileManager::class)->generate($site, $organization);
    expect(Dotenv::parse($file))->toBe($values);

    $diff = app(EnvVarsPullComparer::class)->compare($site, $organization, $file);
    expect($diff->unchanged)->toBe(array_keys($values));
    expect([$diff->new, $diff->changed, $diff->helixOnly, $diff->skipped])->toBe([[], [], [], []]);

    Credential::query()->delete();
    pullEnvFile($site, $organization, $file, EnvVarPullStrategy::MIRROR_SERVER);
    expect(storedEnvValues($organization))->toBe($values);
});

it('fills in references to other variables when it writes the file', function (): void {
    [$site, $organization] = envRoundTripFixture([
        'APP_NAME' => 'My $hop',
        'GREETING' => 'Hi from ${MAIL_FROM_NAME}',
        'LOOP_A' => '${LOOP_B}',
        'LOOP_B' => '${LOOP_A}',
        'MAIL_FROM_NAME' => '${APP_NAME}',
        'UNKNOWN' => '${NOPE}',
    ]);

    expect(Dotenv::parse(app(EnvFileManager::class)->generate($site, $organization)))->toBe([
        'APP_NAME' => 'My $hop',
        'GREETING' => 'Hi from My $hop',
        'LOOP_A' => '${LOOP_A}',
        'LOOP_B' => '${LOOP_B}',
        'MAIL_FROM_NAME' => 'My $hop',
        'UNKNOWN' => '${NOPE}',
    ]);
});

it('does not treat a linked server password as a reference', function (): void {
    [$site, $organization] = envRoundTripFixture(['APP_NAME' => 'Shop', 'URL' => 'db://u:${DB_PASSWORD}@h']);
    $vault = app(CredentialVaultInterface::class);
    $secret = $vault->storeServerSecret($organization, $site->server, 'round-trip-password', 'a${APP_NAME}b');
    $vault->storeEnvVarReference($organization, $site, 'DB_PASSWORD', (string) $secret->getKey());

    expect(Dotenv::parse(app(EnvFileManager::class)->generate($site, $organization)))->toBe([
        'APP_NAME' => 'Shop',
        'DB_PASSWORD' => 'a${APP_NAME}b',
        'URL' => 'db://u:a${APP_NAME}b@h',
    ]);
});

it('keeps a reference on pull when the server has its value', function (string $onServer): void {
    $values = ['APP_NAME' => 'Shop', 'MAIL_FROM_NAME' => '${APP_NAME}'];
    [$site, $organization] = envRoundTripFixture($values);
    $file = "APP_NAME=Shop\nMAIL_FROM_NAME={$onServer}\n";

    expect(app(EnvVarsPullComparer::class)->compare($site, $organization, $file)->changed)->toBe([]);

    pullEnvFile($site, $organization, $file, EnvVarPullStrategy::OVERWRITE_CHANGED);
    expect(storedEnvValues($organization))->toBe($values);
})->with(['"Shop"', '"${APP_NAME}"', '"\${APP_NAME}"']);

it('does not delete a variable whose value on the server cannot be read', function (): void {
    [$site, $organization] = envRoundTripFixture(['APP_KEY' => 'kept', 'GONE' => 'x']);
    $file = "APP_KEY=\"never closed\nB=2\n";

    expect(app(EnvVarsPullComparer::class)->compare($site, $organization, $file)->helixOnly)->toBe(['GONE']);

    pullEnvFile($site, $organization, $file, EnvVarPullStrategy::MIRROR_SERVER);
    expect(storedEnvValues($organization))->toBe(['APP_KEY' => 'kept', 'B' => '2']);
});

it('fills in references for the database browser', function (): void {
    [$site, $organization] = envRoundTripFixture([
        'APP_SLUG' => 'shop',
        'DB_DATABASE' => '${APP_SLUG}_production',
        'DB_HOST' => '127.0.0.1',
        'DB_PASSWORD' => 'secret',
        'DB_USERNAME' => '${APP_SLUG}',
    ]);

    $config = app(SiteDatabaseConnectionResolver::class)->resolve($site, $organization);
    expect([$config->database, $config->username])->toBe(['shop_production', 'shop']);
});

it('leaves a value alone when its references grow too large', function (int $size): void {
    $values = ['V0' => str_repeat('x', $size)];

    for ($i = 1; $i <= 8; $i++) {
        $values["V{$i}"] = str_repeat('${V'.($i - 1).'}', 10);
    }

    $lookups = 0;
    $references = new EnvVarReferences(function (string $name) use ($values, &$lookups): array {
        $lookups++;

        return ['value' => $values[$name], 'literal' => false];
    });

    expect($references->expand('V2', $values['V2']))->toBe($size > 655 ? $values['V2'] : str_repeat('x', $size * 100));
    expect($references->expand('V8', $values['V8']))->toBe($values['V8']);
    expect($lookups)->toBeLessThanOrEqual(8);
})->with([1, 1000]);

function pullEnvFile(Site $site, Organization $organization, string $file, EnvVarPullStrategy $strategy): void
{
    $connection = (new FakeSSHConnection)
        ->connect()
        ->addResponse('test -f *', new SSHResult('test -f', 0, '', '', 0.0))
        ->addResponse('cat *', new SSHResult('cat', 0, $file, '', 0.0));
    $manager = Mockery::mock(ServerConnectionManager::class);
    $manager->shouldReceive('connect')->andReturn($connection);
    app()->instance(ServerConnectionManager::class, $manager);

    app(ApplyEnvVarsPullAction::class)->execute($site, $organization, $strategy);
}

/**
 * @return array<string, string>
 */
function storedEnvValues(Organization $organization): array
{
    return Credential::query()->orderBy('name')->get()
        ->mapWithKeys(static fn (Credential $credential): array => [
            $credential->name => app(CredentialVaultInterface::class)->getSecret((string) $credential->getKey(), $organization),
        ])
        ->all();
}

/**
 * @param  array<string, string>  $variables
 * @return array{0: Site, 1: Organization}
 */
function envRoundTripFixture(array $variables): array
{
    $organization = Organization::query()->create([
        'name' => 'Round Trip Org',
        'slug' => 'round-trip-'.Str::random(6),
        'master_key_encrypted' => '{}',
        'settings' => [],
    ]);
    $organization->generateAndStoreMasterKey();

    $owner = User::factory()->create();
    $organization->users()->attach($owner->getKey(), ['role' => 'owner']);

    $server = Server::query()->withoutGlobalScope('owned_by_organization')->create([
        'organization_id' => (string) $organization->getKey(),
        'hostname' => 'round-trip.test',
        'ip_address' => '10.0.0.73',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
        'provider' => 'generic',
        'status' => 'active',
        'management_mode' => 'managed',
        'created_by' => (string) $owner->getKey(),
        'tags' => [],
        'installed_services' => [],
    ]);

    $site = Site::query()->withoutGlobalScope('owned_by_organization')->create([
        'server_id' => (string) $server->getKey(),
        'organization_id' => (string) $organization->getKey(),
        'domain' => 'round-trip.example.test',
        'aliases' => [],
        'webroot' => '/var/www/round-trip.example.test/current/public',
        'runtime' => 'php',
        'deploy_mode' => 'git',
        'deploy_branch' => 'main',
        'run_migrations' => false,
        'status' => 'active',
    ]);

    foreach ($variables as $name => $value) {
        app(CredentialVaultInterface::class)->storeSecret($organization, $site, $name, $value);
    }

    return [$site, $organization];
}
