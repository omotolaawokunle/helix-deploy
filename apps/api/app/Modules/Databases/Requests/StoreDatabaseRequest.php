<?php

declare(strict_types=1);

namespace App\Modules\Databases\Requests;

use App\Modules\Databases\Rules\DatabaseNameRule;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreDatabaseRequest extends FormRequest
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
            'name' => ['required', 'string', DatabaseNameRule::newDatabase()],
            'username' => ['nullable', 'string', DatabaseNameRule::newUser()],
        ];
    }

    public function engine(): DatabaseEngine
    {
        return DatabaseEngine::from((string) $this->validated('engine'));
    }
}
