<?php

declare(strict_types=1);

namespace App\Modules\Databases\DTOs;

use SensitiveParameter;

final readonly class StorageKeys
{
    public function __construct(
        public string $accessKeyId,
        #[SensitiveParameter]
        public string $secretAccessKey,
    ) {
    }
}
