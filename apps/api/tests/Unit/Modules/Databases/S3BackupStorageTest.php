<?php

declare(strict_types=1);

use App\Modules\Credentials\CredentialVault;
use App\Modules\Databases\Services\S3BackupStorage;
use App\Modules\Organizations\Models\Organization;
use Illuminate\Support\Str;

function storedDestination(?string $endpoint): App\Modules\Databases\Models\BackupDestination
{
    $organization = Organization::query()->create([
        'name' => 'S3 Org', 'slug' => 's3-'.Str::random(6), 'master_key_encrypted' => '{}', 'settings' => [],
    ]);
    $organization->generateAndStoreMasterKey();
    $organization->users()->attach(App\Models\User::factory()->create()->getKey(), ['role' => 'owner']);
    $destination = backupDestination($organization);
    $destination->forceFill(['endpoint' => $endpoint, 'region' => 'eu-central-1'])->save();
    app(CredentialVault::class)->storeCloudProviderCredential(
        $organization,
        $destination->credentialName(),
        '{"accessKeyId":"AKIATEST","secretAccessKey":"very-secret"}',
    );

    return $destination;
}

it('signs links that expire and never contain the secret key', function (?string $endpoint, string $start): void {
    $url = app(S3BackupStorage::class)->uploadUrl(storedDestination($endpoint), 'helix/db/my_app.dump', 900);

    expect($url)->toStartWith($start)
        ->toContain('X-Amz-Expires=900')
        ->toContain('X-Amz-Signature=')
        ->not->toContain('very-secret')
        // Headers curl does not send would make the signature invalid.
        ->toContain('X-Amz-SignedHeaders=host&');
})->with([
    'aws' => [null, 'https://backups.s3.eu-central-1.amazonaws.com/helix/db/my_app.dump?'],
    'compatible' => ['https://fra1.example.test', 'https://fra1.example.test/backups/helix/db/my_app.dump?'],
]);

it('reports an unreachable bucket without the request or the keys', function (): void {
    $storage = app(S3BackupStorage::class);
    $destination = storedDestination('https://127.0.0.1:1');

    try {
        $storage->size($destination, 'x');
        $this->fail('Expected the request to fail.');
    } catch (App\Modules\Databases\Exceptions\BackupStorageException $exception) {
        expect($exception->getMessage())->toStartWith('Could not read from the bucket backups (')
            ->not->toContain('AKIATEST')
            ->not->toContain('127.0.0.1');
    }
});
