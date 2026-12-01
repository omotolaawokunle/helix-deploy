<?php

declare(strict_types=1);

namespace App\Modules\Sites\Contracts;

use App\Modules\Sites\Models\Site;

interface SiteSslProvisionerInterface
{
    public function issue(Site $site): void;

    public function revoke(Site $site): void;

    /**
     * @param bool $force renew now even if the certificate is not yet due (manual renewals);
     *                    certbot otherwise skips certificates more than 30 days from expiry
     */
    public function renew(Site $site, bool $force = false): void;
}
