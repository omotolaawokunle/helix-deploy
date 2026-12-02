<?php

declare(strict_types=1);

namespace App\Modules\Databases\Requests;

use App\Modules\Databases\DTOs\StorageKeys;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateBackupDestinationRequest extends FormRequest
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
            'accessKeyId' => ['nullable', 'required_with:secretAccessKey', 'string', 'max:255'],
            'secretAccessKey' => ['nullable', 'required_with:accessKeyId', 'string', 'max:255'],
        ];
    }

    public function storageKeys(): ?StorageKeys
    {
        return $this->validated('secretAccessKey') !== null
            ? new StorageKeys((string) $this->validated('accessKeyId'), (string) $this->validated('secretAccessKey'))
            : null;
    }
}
