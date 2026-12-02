<?php

declare(strict_types=1);

namespace App\Modules\Databases\Requests;

use App\Modules\Databases\DTOs\StorageKeys;
use Illuminate\Foundation\Http\FormRequest;

final class StoreBackupDestinationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            // Signed links are as good as the files they open, so plain http is refused.
            'endpoint' => ['nullable', 'string', 'max:255', 'regex:#^https://[A-Za-z0-9.-]+(:\d{1,5})?/?$#D'],
            'region' => ['required', 'string', 'regex:/^[a-z0-9-]{1,64}$/D'],
            'bucket' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D'],
            'prefix' => ['nullable', 'string', 'max:200', 'regex:#^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*$#D'],
            'accessKeyId' => ['required', 'string', 'max:255'],
            'secretAccessKey' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'endpoint.regex' => 'Enter the address only, starting with https://, for example https://fra1.digitaloceanspaces.com.',
            'region.regex' => 'Enter a region such as eu-central-1, or auto.',
            'bucket.regex' => 'Enter the bucket name only, not its address.',
            'prefix.regex' => 'Use letters, digits, dashes and underscores, with / between folders.',
        ];
    }

    /**
     * @return array{name: string, endpoint: ?string, region: string, bucket: string, prefix: string}
     */
    public function attributesToStore(): array
    {
        $endpoint = $this->validated('endpoint');

        return [
            'name' => (string) $this->validated('name'),
            'endpoint' => is_string($endpoint) ? rtrim($endpoint, '/') : null,
            'region' => (string) $this->validated('region'),
            'bucket' => (string) $this->validated('bucket'),
            'prefix' => (string) $this->validated('prefix'),
        ];
    }

    public function storageKeys(): StorageKeys
    {
        return new StorageKeys((string) $this->validated('accessKeyId'), (string) $this->validated('secretAccessKey'));
    }
}
