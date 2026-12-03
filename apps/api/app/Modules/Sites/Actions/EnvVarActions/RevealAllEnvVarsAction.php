<?php

declare(strict_types=1);

namespace App\Modules\Sites\Actions\EnvVarActions;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Credentials\Enums\CredentialType;
use App\Modules\Credentials\Models\Credential;
use App\Modules\Credentials\RoutineCredentialUse;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\EnvVarValueResolver;

/**
 * Reads the values that can be edited as text. Variables that are linked to a server credential
 * are left out: their value belongs to the server.
 */
final class RevealAllEnvVarsAction
{
    public function __construct(
        private readonly EnvVarValueResolver $envVarValueResolver,
    ) {}

    /**
     * @return list<array{key: string, value: string}>
     */
    public function execute(Site $site, Organization $org): array
    {
        $variables = Credential::query()
            ->forOrganization($org)
            ->where('credentialable_type', $site->getMorphClass())
            ->where('credentialable_id', (string) $site->getKey())
            ->ofType(CredentialType::ENV_VAR)
            ->whereNull('referenced_credential_id')
            ->orderBy('name')
            ->get();

        if ($variables->isEmpty()) {
            return [];
        }

        try {
            return RoutineCredentialUse::recordedByCaller(
                fn (): array => $variables
                    ->map(fn (Credential $variable): array => [
                        'key' => $variable->name,
                        'value' => $this->envVarValueResolver->resolve($variable, $org),
                    ])
                    ->values()
                    ->all(),
            );
        } finally {
            AuditLog::record(
                operation: 'env_vars.revealed',
                resource: $site,
                afterState: [
                    'site_id' => (string) $site->getKey(),
                    'count' => $variables->count(),
                    'names' => $variables->pluck('name')->all(),
                ],
            );
        }
    }
}
