<?php

declare(strict_types=1);

namespace App\Modules\Deployments\Requests;

use App\Packages\Execution\Support\GitCheckout;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreDeploymentRequest extends FormRequest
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
            'branch' => ['sometimes', 'nullable', 'string', 'max:255'],
            'commit' => ['sometimes', 'nullable', 'string', 'prohibits:tag', $this->matches(
                GitCheckout::isCommit(...),
                'Enter a commit hash: 7 to 40 characters, 0-9 and a-f.',
            )],
            'tag' => ['sometimes', 'nullable', 'string', $this->matches(
                GitCheckout::isTag(...),
                'Enter a tag name, for example v1.4.0.',
            )],
        ];
    }

    /**
     * @param Closure(string): bool $isValid
     */
    private function matches(Closure $isValid, string $message): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($isValid, $message): void {
            if (! is_string($value) || ! $isValid($value)) {
                $fail($message);
            }
        };
    }

    public function commit(): ?string
    {
        return $this->validated('commit');
    }

    public function tag(): ?string
    {
        return $this->validated('tag');
    }

    public function branch(): ?string
    {
        $branch = $this->validated('branch');

        return is_string($branch) && $branch !== '' ? $branch : null;
    }
}
