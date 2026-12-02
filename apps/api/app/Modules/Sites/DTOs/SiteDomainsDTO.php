<?php

declare(strict_types=1);

namespace App\Modules\Sites\DTOs;

final readonly class SiteDomainsDTO
{
    /**
     * @param list<string> $aliases
     * @param list<string> $redirectDomains
     * @param list<array{from: string, to: string, status: int}> $redirects
     */
    public function __construct(
        public string $domain,
        public array $aliases,
        public array $redirectDomains,
        public array $redirects,
        public bool $replaceNginxConfig = false,
    ) {
    }
}
