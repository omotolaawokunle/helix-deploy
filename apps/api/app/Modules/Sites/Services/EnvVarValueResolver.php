<?php

declare(strict_types=1);

namespace App\Modules\Sites\Services;

use App\Modules\Credentials\Contracts\CredentialVaultInterface;
use App\Modules\Credentials\Enums\CredentialType;
use App\Modules\Credentials\Models\Credential;
use App\Modules\Organizations\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

final class EnvVarValueResolver
{
    public function __construct(
        private readonly CredentialVaultInterface $credentialVault,
    ) {}

    public function isReference(Credential $credential): bool
    {
        return $credential->referenced_credential_id !== null;
    }

    public function resolve(Credential $envVarCredential, Organization $org): string
    {
        $this->assertEnvVar($envVarCredential);

        if ($envVarCredential->referenced_credential_id === null) {
            return $this->credentialVault->getSecret((string) $envVarCredential->getKey(), $org);
        }

        return $this->credentialVault->getServerSecret((string) $envVarCredential->referenced_credential_id, $org);
    }

    /**
     * The value as the app gets it, with ${NAME} filled in.
     *
     * @param  Collection<string, Credential>  $variables  All variables of the site, by name
     */
    public function resolveExpanded(Credential $variable, Collection $variables, Organization $org): string
    {
        return $this->expand($this->resolve($variable, $org), $variable, $variables, $org);
    }

    /**
     * True when the value on the server is what Helix has, with ${NAME} filled in or not.
     *
     * @param  Collection<string, Credential>  $variables  All variables of the site, by name
     */
    public function matchesServer(
        Credential $variable,
        Collection $variables,
        Organization $org,
        string $serverValue,
    ): bool {
        $value = $this->resolve($variable, $org);

        return $value === $serverValue
            || $this->expand($value, $variable, $variables, $org) === $serverValue;
    }

    /**
     * @param  Collection<string, Credential>  $variables
     */
    private function expand(string $value, Credential $variable, Collection $variables, Organization $org): string
    {
        // The value of a server credential is a secret that was made there, never a reference.
        if ($this->isReference($variable)) {
            return $value;
        }

        $references = new EnvVarReferences(function (string $name) use ($variables, $org): ?array {
            $referenced = $variables->get($name);

            return $referenced === null ? null : [
                'value' => $this->resolve($referenced, $org),
                'literal' => $this->isReference($referenced),
            ];
        });

        return $references->expand((string) $variable->name, $value);
    }

    private function assertEnvVar(Credential $credential): void
    {
        if ($credential->type !== CredentialType::ENV_VAR) {
            throw new AuthorizationException('Credential is not an environment variable.');
        }
    }
}
