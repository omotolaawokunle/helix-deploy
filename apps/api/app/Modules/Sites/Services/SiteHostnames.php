<?php

declare(strict_types=1);

namespace App\Modules\Sites\Services;

use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Models\Site;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Keeps two sites on one server from answering for the same hostname (nginx would pick
 * one silently) or sharing the same files.
 */
final class SiteHostnames
{
    /**
     * @param array<string, string> $fieldsByHostname Hostname => request field to blame.
     */
    public function assertAvailable(Server $server, array $fieldsByHostname, ?Site $except = null): void
    {
        $errors = [];

        foreach ($this->sitesOn($server, $except) as $other) {
            $pending = is_array($other->domain_update) && $other->domain_update['status'] === 'applying'
                ? [$other->domain_update['domain'], ...$other->domain_update['aliases'], ...$other->domain_update['redirectDomains']]
                : [];
            $taken = array_map('strtolower', [...$other->hostnames(), ...$pending]);

            foreach ($fieldsByHostname as $hostname => $field) {
                if (in_array(strtolower((string) $hostname), $taken, true)) {
                    $errors[$field] = ["{$hostname} is already used by the site {$other->domain} on this server."];
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function availableSystemName(Server $server, string $domain): string
    {
        $taken = $this->sitesOn($server)->map(static fn (Site $site): string => strtolower($site->systemName()))->all();
        $name = $domain;

        for ($suffix = 2; in_array(strtolower($name), $taken, true); $suffix++) {
            $name = $domain.'-'.$suffix;
        }

        return $name;
    }

    /**
     * @return Collection<int, Site>
     */
    private function sitesOn(Server $server, ?Site $except = null): Collection
    {
        return Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('server_id', (string) $server->getKey())
            ->when($except !== null, static fn ($query) => $query->whereKeyNot($except?->getKey()))
            ->get();
    }
}
