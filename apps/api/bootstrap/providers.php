<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\HorizonServiceProvider::class,
    App\Packages\Encryption\PackageServiceProvider::class,
    App\Packages\Agent\AgentPackageServiceProvider::class,
    App\Packages\SSH\SSHPackageServiceProvider::class,
];
