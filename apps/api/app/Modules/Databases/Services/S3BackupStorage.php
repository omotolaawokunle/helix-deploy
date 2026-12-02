<?php

declare(strict_types=1);

namespace App\Modules\Databases\Services;

use App\Modules\Credentials\CredentialVault;
use App\Modules\Databases\Contracts\BackupStorageInterface;
use App\Modules\Databases\DTOs\StorageKeys;
use App\Modules\Databases\Exceptions\BackupStorageException;
use App\Modules\Databases\Models\BackupDestination;
use App\Modules\Organizations\Models\Organization;
use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use Illuminate\Support\Str;

final class S3BackupStorage implements BackupStorageInterface
{
    public function __construct(
        private readonly CredentialVault $credentialVault,
    ) {
    }

    public function verify(BackupDestination $destination, StorageKeys $keys): void
    {
        $client = $this->client($destination, $keys);
        $object = [
            'Bucket' => $destination->bucket,
            'Key' => ltrim($destination->prefix.'/helixdeploy-check-'.Str::uuid(), '/'),
        ];

        $this->attempt('write to', $destination, static fn () => $client->putObject([...$object, 'Body' => 'ok']));
        $this->attempt('read from', $destination, static fn () => $client->headObject($object));
        $this->attempt('delete from', $destination, static fn () => $client->deleteObject($object));
    }

    public function uploadUrl(BackupDestination $destination, string $key, int $seconds): string
    {
        return $this->signedUrl('PutObject', $destination, $key, $seconds);
    }

    public function downloadUrl(BackupDestination $destination, string $key, int $seconds): string
    {
        return $this->signedUrl('GetObject', $destination, $key, $seconds);
    }

    public function size(BackupDestination $destination, string $key): int
    {
        $client = $this->client($destination, $this->keys($destination));

        return (int) $this->attempt('read from', $destination, static fn () => $client->headObject([
            'Bucket' => $destination->bucket,
            'Key' => $key,
        ])['ContentLength']);
    }

    public function delete(BackupDestination $destination, string $key): void
    {
        $client = $this->client($destination, $this->keys($destination));

        $this->attempt('delete from', $destination, static fn () => $client->deleteObject([
            'Bucket' => $destination->bucket,
            'Key' => $key,
        ]));
    }

    private function signedUrl(string $operation, BackupDestination $destination, string $key, int $seconds): string
    {
        $client = $this->client($destination, $this->keys($destination));
        $command = $client->getCommand($operation, ['Bucket' => $destination->bucket, 'Key' => $key]);

        return (string) $client->createPresignedRequest($command, "+{$seconds} seconds")->getUri();
    }

    private function client(BackupDestination $destination, StorageKeys $keys): S3Client
    {
        return new S3Client([
            'version' => 'latest',
            'region' => $destination->region,
            'credentials' => ['key' => $keys->accessKeyId, 'secret' => $keys->secretAccessKey],
            // Newer SDKs add checksum headers that R2, Spaces and others reject.
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'http' => ['connect_timeout' => 5, 'timeout' => 15],
            'retries' => 1,
            ...($destination->endpoint !== null
                ? ['endpoint' => $destination->endpoint, 'use_path_style_endpoint' => true]
                : []),
        ]);
    }

    private function keys(BackupDestination $destination): StorageKeys
    {
        $organization = Organization::query()->findOrFail($destination->organization_id);
        $payload = json_decode(
            $this->credentialVault->getCloudProviderCredential($organization, $destination->credentialName()),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        return new StorageKeys((string) $payload['accessKeyId'], (string) $payload['secretAccessKey']);
    }

    /**
     * @template T
     *
     * @param callable(): T $request
     * @return T
     */
    private function attempt(string $action, BackupDestination $destination, callable $request): mixed
    {
        try {
            return $request();
        } catch (AwsException $exception) {
            // Only the error code: the full message includes the signed request and the
            // response of whatever host the endpoint points at.
            $code = $exception->getAwsErrorCode()
                ?? ($exception->getStatusCode() !== null ? 'HTTP '.$exception->getStatusCode() : 'no response');

            throw new BackupStorageException("Could not {$action} the bucket {$destination->bucket} ({$code}).");
        }
    }
}
