<?php

declare(strict_types=1);

namespace App\Modules\Databases\Requests;

use App\Modules\Databases\Rules\DatabaseNameRule;
use App\Modules\Databases\Services\BackupScheduleService;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveBackupScheduleRequest extends FormRequest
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
            'database' => ['required', 'string', DatabaseNameRule::existingDatabase()],
            'destinationId' => ['required', 'uuid'],
            'cronExpression' => ['required', 'string', 'max:100', static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! BackupScheduleService::isAllowed($value)) {
                    $fail('Enter a valid schedule that runs at most once an hour.');
                }
            }],
            'keepLast' => ['required', 'integer', 'min:1', 'max:365'],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }

    public function engine(): DatabaseEngine
    {
        return DatabaseEngine::from((string) $this->validated('engine'));
    }
}
