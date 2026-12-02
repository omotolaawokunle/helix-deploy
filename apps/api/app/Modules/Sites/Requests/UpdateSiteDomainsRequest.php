<?php

declare(strict_types=1);

namespace App\Modules\Sites\Requests;

use App\Modules\Sites\DTOs\SiteDomainsDTO;
use App\Modules\Sites\Rules\Hostname;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class UpdateSiteDomainsRequest extends FormRequest
{
    /** Both end up inside quotes in nginx config, where $ starts a variable. */
    private const PATH = '#^/[A-Za-z0-9._~/@+:,-]*$#D';

    private const TARGET = '~^(?:/|https?://[A-Za-z0-9])[A-Za-z0-9._\~:/?\#@!&()*+,=%-]*$~D';

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $lower = static fn (mixed $value): mixed => is_string($value) ? strtolower(trim($value)) : $value;

        $this->merge([
            'domain' => $lower($this->input('domain')),
            ...array_map(
                static fn (mixed $names): mixed => is_array($names) ? array_map($lower, $names) : $names,
                $this->only(['aliases', 'redirectDomains']),
            ),
        ]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'domain' => ['required', 'string', new Hostname],
            'aliases' => ['present', 'array', 'list', 'max:30'],
            'aliases.*' => ['string', new Hostname],
            'redirectDomains' => ['present', 'array', 'list', 'max:30'],
            'redirectDomains.*' => ['string', new Hostname],
            'redirects' => ['present', 'array', 'list', 'max:200'],
            'redirects.*.from' => ['required', 'string', 'max:500', 'distinct', 'regex:'.self::PATH, 'not_regex:#^/\.well-known/#'],
            'redirects.*.to' => ['required', 'string', 'max:1000', 'regex:'.self::TARGET],
            'redirects.*.status' => ['required', 'integer', Rule::in([301, 302])],
            'replaceNginxConfig' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'redirects.*.from.regex' => 'A redirect starts from a path on this site, such as /old-page.',
            'redirects.*.from.not_regex' => 'Paths under /.well-known/ are needed for certificates.',
            'redirects.*.from.distinct' => ':input is redirected more than once.',
            'redirects.*.to.regex' => 'A redirect goes to a path such as /new-page, or an address starting with http:// or https://.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $dto = $this->toDto();
            $seen = [$dto->domain => true];

            foreach (['aliases' => $dto->aliases, 'redirectDomains' => $dto->redirectDomains] as $field => $names) {
                foreach ($names as $name) {
                    if (isset($seen[$name])) {
                        $validator->errors()->add($field, "{$name} is listed more than once.");
                    }

                    $seen[$name] = true;
                }
            }

            $this->rejectLoops($validator, $dto);
        });
    }

    public function toDto(): SiteDomainsDTO
    {
        return new SiteDomainsDTO(
            domain: (string) $this->input('domain'),
            aliases: array_values($this->input('aliases')),
            redirectDomains: array_values($this->input('redirectDomains')),
            redirects: array_map(static fn (array $redirect): array => [
                'from' => (string) $redirect['from'],
                'to' => (string) $redirect['to'],
                'status' => (int) $redirect['status'],
            ], array_values($this->input('redirects'))),
            replaceNginxConfig: $this->boolean('replaceNginxConfig'),
        );
    }

    private function rejectLoops(Validator $validator, SiteDomainsDTO $dto): void
    {
        $targets = array_column($dto->redirects, 'to', 'from');
        $own = [$dto->domain, ...$dto->aliases, ...$dto->redirectDomains];

        $pathOnThisSite = static function (string $target) use ($own): ?string {
            $parts = parse_url($target);

            return ! isset($parts['host']) || in_array(strtolower($parts['host']), $own, true)
                ? ($parts['path'] ?? '/')
                : null;
        };

        foreach (array_keys($targets) as $start) {
            $path = (string) $start;
            $visited = [];

            while ($path !== null && isset($targets[$path])) {
                if (isset($visited[$path])) {
                    $validator->errors()->add('redirects', "The redirect from {$start} never ends: it leads back to itself.");

                    return;
                }

                $visited[$path] = true;
                $path = $pathOnThisSite($targets[$path]);
            }
        }
    }
}
