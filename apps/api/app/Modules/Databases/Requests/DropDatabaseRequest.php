<?php

declare(strict_types=1);

namespace App\Modules\Databases\Requests;

use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class DropDatabaseRequest extends FormRequest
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
            'engine' => ['required', Rule::enum(DatabaseEngine::class)],
        ];
    }

    public function engine(): DatabaseEngine
    {
        return DatabaseEngine::from((string) $this->validated('engine'));
    }
}
