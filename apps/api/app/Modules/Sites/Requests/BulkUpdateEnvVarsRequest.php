<?php

declare(strict_types=1);

namespace App\Modules\Sites\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BulkUpdateEnvVarsRequest extends FormRequest
{
    private const MAX_VARIABLES = 500;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * An empty value is allowed here, because a .env file often has them (MAIL_USERNAME=).
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'set' => ['required_without:delete', 'array', 'list', 'max:'.self::MAX_VARIABLES],
            'set.*' => ['required', 'array:key,value'],
            'set.*.key' => ['required', 'string', 'max:255', 'regex:/^[A-Z][A-Z0-9_]*$/D', 'distinct:strict'],
            'set.*.value' => ['present', 'string', 'max:65535'],
            'delete' => ['required_without:set', 'array', 'list', 'max:'.self::MAX_VARIABLES],
            'delete.*' => ['required', 'string', 'max:255', 'distinct:strict'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'set.max' => 'You can save at most :max variables at once.',
            'delete.max' => 'You can delete at most :max variables at once.',
            'set.*.key.regex' => 'A variable name starts with a capital letter and has only capital letters, numbers and underscores.',
            'set.*.key.distinct' => 'Each variable can be in the list only once.',
        ];
    }

    /**
     * Names the variable in an error, instead of its position in the list.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributes = [];
        $set = $this->input('set');

        foreach (is_array($set) ? $set : [] as $index => $entry) {
            $key = is_array($entry) ? ($entry['key'] ?? null) : null;

            if (is_string($key) && $key !== '') {
                $attributes["set.{$index}.value"] = "value of {$key}";
            }
        }

        return $attributes;
    }

    /**
     * @return array<string, string>
     */
    public function valuesToSet(): array
    {
        return array_column($this->validated('set') ?? [], 'value', 'key');
    }

    /**
     * @return list<string>
     */
    public function namesToDelete(): array
    {
        return array_values($this->validated('delete') ?? []);
    }
}
