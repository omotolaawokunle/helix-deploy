<?php

declare(strict_types=1);

namespace App\Modules\Databases\Requests;

use App\Modules\Databases\Rules\DatabaseNameRule;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreDatabaseUserRequest extends FormRequest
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
            'username' => ['required', 'string', DatabaseNameRule::newUser()],
            'database' => ['required', 'string', DatabaseNameRule::existingDatabase()],
        ];
    }

    public function engine(): DatabaseEngine
    {
        return DatabaseEngine::from((string) $this->validated('engine'));
    }
}
