<?php

declare(strict_types=1);

namespace App\Modules\Sites\Actions\EnvVarActions;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Credentials\Contracts\CredentialVaultInterface;
use App\Modules\Credentials\Enums\CredentialType;
use App\Modules\Credentials\Models\Credential;
use App\Modules\Credentials\RoutineCredentialUse;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\EnvVarValueResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Applies many changes at once, or none of them. Variables that are not named stay as they are,
 * so two people who edit different variables do not undo each other's work.
 */
final class BulkUpdateEnvVarsAction
{
    public function __construct(
        private readonly CredentialVaultInterface $credentialVault,
        private readonly EnvVarValueResolver $envVarValueResolver,
    ) {}

    /**
     * @param  array<string, string>  $set  Values by name
     * @param  list<string>  $delete  Names. A name that is already gone is not an error.
     * @return array{created: list<string>, updated: list<string>, deleted: list<string>, unchanged: list<string>}
     */
    public function execute(Site $site, Organization $org, array $set, array $delete): array
    {
        $this->refuseNamesInBoth($set, $delete);

        return DB::transaction(function () use ($site, $org, $set, $delete): array {
            // Nothing else stops two requests from creating the same name at the same time.
            Site::query()
                ->withoutGlobalScope('owned_by_organization')
                ->whereKey($site->getKey())
                ->lockForUpdate()
                ->first();

            $existing = Credential::query()
                ->forOrganization($org)
                ->where('credentialable_type', $site->getMorphClass())
                ->where('credentialable_id', (string) $site->getKey())
                ->ofType(CredentialType::ENV_VAR)
                ->get()
                ->keyBy('name');

            $this->refuseLinked($existing->whereNotNull('referenced_credential_id')->keys()->all(), $set, $delete);

            $result = RoutineCredentialUse::recordedByCaller(function () use ($site, $org, $set, $delete, $existing): array {
                $result = ['created' => [], 'updated' => [], 'deleted' => [], 'unchanged' => []];

                foreach ($set as $name => $value) {
                    $variable = $existing->get($name);

                    if ($variable === null) {
                        $this->credentialVault->storeSecret($org, $site, $name, $value);
                        $result['created'][] = $name;
                    } elseif ($this->envVarValueResolver->resolve($variable, $org) === $value) {
                        $result['unchanged'][] = $name;
                    } else {
                        $this->credentialVault->updateSecret((string) $variable->getKey(), $org, $value);
                        $result['updated'][] = $name;
                    }
                }

                foreach ($delete as $name) {
                    $variable = $existing->get($name);

                    if ($variable !== null) {
                        $this->credentialVault->delete((string) $variable->getKey(), $org);
                        $result['deleted'][] = $name;
                    }
                }

                return $result;
            });

            if ($result['created'] !== [] || $result['updated'] !== [] || $result['deleted'] !== []) {
                AuditLog::record(
                    operation: 'env_vars.bulk_updated',
                    resource: $site,
                    afterState: [
                        'site_id' => (string) $site->getKey(),
                        'created' => $result['created'],
                        'updated' => $result['updated'],
                        'deleted' => $result['deleted'],
                    ],
                );
            }

            return $result;
        });
    }

    /**
     * @param  array<string, string>  $set
     * @param  list<string>  $delete
     */
    private function refuseNamesInBoth(array $set, array $delete): void
    {
        $both = array_intersect(array_keys($set), $delete);

        if ($both !== []) {
            throw ValidationException::withMessages([
                'delete' => [sprintf('%s cannot be saved and deleted at the same time.', implode(', ', $both))],
            ]);
        }
    }

    /**
     * @param  list<string>  $linked
     * @param  array<string, string>  $set
     * @param  list<string>  $delete
     */
    private function refuseLinked(array $linked, array $set, array $delete): void
    {
        $refused = array_intersect($linked, [...array_keys($set), ...$delete]);

        if ($refused !== []) {
            throw ValidationException::withMessages([
                'set' => [sprintf(
                    'Linked to a server credential, so not editable here: %s. Nothing was saved.',
                    implode(', ', $refused),
                )],
            ]);
        }
    }
}
