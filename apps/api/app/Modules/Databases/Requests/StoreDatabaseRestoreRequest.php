<?php

declare(strict_types=1);

namespace App\Modules\Databases\Requests;

use App\Modules\Databases\Rules\DatabaseNameRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreDatabaseRestoreRequest extends FormRequest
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
            'backupId' => ['required', 'uuid'],
            'mode' => ['required', Rule::in(['new', 'replace'])],
            'database' => ['required', 'string', $this->input('mode') === 'new'
                ? DatabaseNameRule::newDatabase()
                : DatabaseNameRule::existingDatabase()],
            'username' => ['nullable', 'string', 'prohibited_unless:mode,new', DatabaseNameRule::newUser()],
        ];
    }
}
