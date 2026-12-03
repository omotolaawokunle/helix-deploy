<?php

declare(strict_types=1);

namespace App\Modules\Servers\Services;

use App\Modules\Credentials\Models\Credential;
use App\Modules\Databases\Models\DatabaseUser;

class ServerServiceCredentialRegistry
{
    /**
     * Also knows the passwords of database users, which are found by their credential.
     *
     * @return array{serviceKey: string, label: string}|null
     */
    public function metadataForLinking(Credential $credential): ?array
    {
        $metadata = $this->metadataForName((string) $credential->name);

        if ($metadata !== null) {
            return $metadata;
        }

        $user = DatabaseUser::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('credential_id', (string) $credential->getKey())
            ->first();

        return $user === null ? null : [
            'serviceKey' => $user->engine->value,
            'label' => sprintf('Password of database user %s', $user->username),
        ];
    }

    /**
     * @return array{serviceKey: string, label: string}|null
     */
    public function metadataForName(string $name): ?array
    {
        if (str_ends_with($name, '-postgresql-deploy-password')) {
            return ['serviceKey' => 'postgresql', 'label' => 'PostgreSQL deploy password'];
        }

        if (str_ends_with($name, '-mysql-deploy-password')) {
            return ['serviceKey' => 'mysql', 'label' => 'MySQL deploy password'];
        }

        if (str_ends_with($name, '-redis-password')) {
            return ['serviceKey' => 'redis', 'label' => 'Redis password'];
        }

        return null;
    }
}
