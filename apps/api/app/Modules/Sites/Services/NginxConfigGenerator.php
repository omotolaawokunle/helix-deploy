<?php

declare(strict_types=1);

namespace App\Modules\Sites\Services;

use App\Modules\Sites\Contracts\NginxConfigGeneratorInterface;
use App\Modules\Sites\Enums\Runtime;
use App\Modules\Sites\Enums\SslStatus;
use App\Modules\Sites\Models\Site;
use InvalidArgumentException;

class NginxConfigGenerator implements NginxConfigGeneratorInterface
{
    public function generate(Site $site): string
    {
        $ssl = $this->hasActiveSsl($site);
        $config = $ssl ? $this->generateWithSsl($site) : $this->withRedirects($this->generateWithoutSsl($site), $site);
        $redirectDomains = implode(' ', $site->redirect_domains ?? []);

        // Last in the file: server discovery takes a site's domain from the first server_name.
        return $redirectDomains === ''
            ? $config
            : $config."\n\n".$this->redirectDomainConfig($site, $redirectDomains, $ssl);
    }

    private function generateWithoutSsl(Site $site): string
    {
        $serverNames = $this->serverNames($site);
        $webroot = $site->webroot;
        $logName = $site->systemName();

        return match ($site->runtime) {
            Runtime::PHP => $this->phpConfig($serverNames, $webroot, $logName, $site->php_version),
            Runtime::NODEJS, Runtime::PYTHON, Runtime::GO, Runtime::DOCKER => $this->proxyConfig(
                $serverNames,
                $webroot,
                $logName,
                $this->resolveAppPort($site),
            ),
            Runtime::STATIC => $this->staticConfig($serverNames, $webroot, $logName),
        };
    }

    private function generateWithSsl(Site $site): string
    {
        $serverNames = $this->serverNames($site);
        $logName = $site->systemName();
        $webroot = $site->webroot;
        $certPath = $this->certificatePath($site);

        $httpsBlock = match ($site->runtime) {
            Runtime::PHP => $this->phpSslConfig($serverNames, $webroot, $logName, $site->php_version, $certPath),
            Runtime::NODEJS, Runtime::PYTHON, Runtime::GO, Runtime::DOCKER => $this->proxySslConfig(
                $serverNames,
                $logName,
                $this->resolveAppPort($site),
                $certPath,
            ),
            Runtime::STATIC => $this->staticSslConfig($serverNames, $webroot, $logName, $certPath),
        };

        return $this->httpRedirectConfig($serverNames, $webroot)."\n\n".$this->withRedirects($httpsBlock, $site);
    }

    /**
     * Exact-match locations, which nginx prefers over every other kind.
     */
    private function withRedirects(string $serverBlock, Site $site): string
    {
        $locations = '';

        foreach ($site->redirects ?? [] as $redirect) {
            $target = (string) $redirect['to'];

            // Keep the visitor's query string unless the target brings its own.
            if (strpbrk($target, '?#') === false) {
                $target .= '$is_args$args';
            }

            $locations .= sprintf(
                "    location = \"%s\" {\n        return %d \"%s\";\n    }\n\n",
                $redirect['from'],
                $redirect['status'],
                $target,
            );
        }

        if ($locations === '') {
            return $serverBlock;
        }

        $position = strpos($serverBlock, '    location / {');

        return substr_replace($serverBlock, $locations, $position === false ? 0 : $position, 0);
    }

    /**
     * Other domains that send visitors to the same page on the main one.
     */
    private function redirectDomainConfig(Site $site, string $serverNames, bool $ssl): string
    {
        $target = ($ssl ? 'https' : 'http').'://'.$site->domain;

        $http = <<<NGINX
server {
    listen 80;
    server_name {$serverNames};

    location /.well-known/acme-challenge/ {
        root {$site->webroot};
    }

    location / {
        return 301 {$target}\$request_uri;
    }
}
NGINX;

        if (! $ssl) {
            return $http;
        }

        $certPath = $this->certificatePath($site);

        return $http."\n\n".<<<NGINX
server {
    listen 443 ssl http2;
    server_name {$serverNames};

    ssl_certificate {$certPath}/fullchain.pem;
    ssl_certificate_key {$certPath}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;

    return 301 {$target}\$request_uri;
}
NGINX;
    }

    private function hasActiveSsl(Site $site): bool
    {
        if ($site->ssl_status instanceof SslStatus) {
            return $site->ssl_status === SslStatus::ACTIVE;
        }

        return $site->ssl_status === SslStatus::ACTIVE->value;
    }

    private function certificatePath(Site $site): string
    {
        return '/etc/letsencrypt/live/'.$site->systemName();
    }

    private function serverNames(Site $site): string
    {
        $names = array_filter([$site->domain, ...($site->aliases ?? [])]);

        return implode(' ', $names);
    }

    private function httpRedirectConfig(string $serverNames, string $webroot): string
    {
        return <<<NGINX
server {
    listen 80;
    server_name {$serverNames};

    location /.well-known/acme-challenge/ {
        root {$webroot};
    }

    location / {
        return 301 https://\$host\$request_uri;
    }
}
NGINX;
    }

    private function phpConfig(string $serverNames, string $webroot, string $domain, ?string $phpVersion): string
    {
        $version = $phpVersion ?? '8.3';
        $socket = '/var/run/php/php'.$version.'-fpm.sock';

        return <<<NGINX
server {
    listen 80;
    server_name {$serverNames};
    root {$webroot};
    index index.php index.html;
    client_max_body_size 100M;
    gzip on;
    gzip_types text/css application/javascript application/json;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ \.php$ {
        fastcgi_split_path_info ^(.+\.php)(/.+)$;
        fastcgi_pass unix:{$socket};
        fastcgi_index index.php;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }

    access_log /var/log/nginx/{$domain}-access.log;
    error_log  /var/log/nginx/{$domain}-error.log;
}
NGINX;
    }

    private function phpSslConfig(
        string $serverNames,
        string $webroot,
        string $domain,
        ?string $phpVersion,
        string $certPath,
    ): string {
        $version = $phpVersion ?? '8.3';
        $socket = '/var/run/php/php'.$version.'-fpm.sock';

        return <<<NGINX
server {
    listen 443 ssl http2;
    server_name {$serverNames};
    root {$webroot};
    index index.php index.html;
    client_max_body_size 100M;
    gzip on;
    gzip_types text/css application/javascript application/json;

    ssl_certificate {$certPath}/fullchain.pem;
    ssl_certificate_key {$certPath}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ \.php$ {
        fastcgi_split_path_info ^(.+\.php)(/.+)$;
        fastcgi_pass unix:{$socket};
        fastcgi_index index.php;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }

    access_log /var/log/nginx/{$domain}-access.log;
    error_log  /var/log/nginx/{$domain}-error.log;
}
NGINX;
    }

    private function proxyConfig(string $serverNames, string $webroot, string $domain, int $port): string
    {
        return <<<NGINX
server {
    listen 80;
    server_name {$serverNames};
    client_max_body_size 100M;
    gzip on;
    gzip_types text/css application/javascript application/json;

    location /.well-known/acme-challenge/ {
        root {$webroot};
    }

    location / {
        proxy_pass http://127.0.0.1:{$port};
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection 'upgrade';
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_cache_bypass \$http_upgrade;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }

    access_log /var/log/nginx/{$domain}-access.log;
    error_log  /var/log/nginx/{$domain}-error.log;
}
NGINX;
    }

    private function proxySslConfig(string $serverNames, string $domain, int $port, string $certPath): string
    {
        return <<<NGINX
server {
    listen 443 ssl http2;
    server_name {$serverNames};
    client_max_body_size 100M;
    gzip on;
    gzip_types text/css application/javascript application/json;

    ssl_certificate {$certPath}/fullchain.pem;
    ssl_certificate_key {$certPath}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;

    location / {
        proxy_pass http://127.0.0.1:{$port};
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection 'upgrade';
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_cache_bypass \$http_upgrade;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }

    access_log /var/log/nginx/{$domain}-access.log;
    error_log  /var/log/nginx/{$domain}-error.log;
}
NGINX;
    }

    private function staticConfig(string $serverNames, string $webroot, string $domain): string
    {
        return <<<NGINX
server {
    listen 80;
    server_name {$serverNames};
    root {$webroot};
    index index.html;
    client_max_body_size 100M;
    gzip on;
    gzip_types text/css application/javascript application/json;

    location / {
        try_files \$uri \$uri/ =404;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }

    access_log /var/log/nginx/{$domain}-access.log;
    error_log  /var/log/nginx/{$domain}-error.log;
}
NGINX;
    }

    private function staticSslConfig(string $serverNames, string $webroot, string $domain, string $certPath): string
    {
        return <<<NGINX
server {
    listen 443 ssl http2;
    server_name {$serverNames};
    root {$webroot};
    index index.html;
    client_max_body_size 100M;
    gzip on;
    gzip_types text/css application/javascript application/json;

    ssl_certificate {$certPath}/fullchain.pem;
    ssl_certificate_key {$certPath}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;

    location / {
        try_files \$uri \$uri/ =404;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }

    access_log /var/log/nginx/{$domain}-access.log;
    error_log  /var/log/nginx/{$domain}-error.log;
}
NGINX;
    }

    private function resolveAppPort(Site $site): int
    {
        if ($site->app_port !== null && $site->app_port > 0) {
            return (int) $site->app_port;
        }

        throw new InvalidArgumentException(sprintf(
            'Site [%s] requires app_port for runtime [%s].',
            (string) $site->getKey(),
            $site->runtime->value,
        ));
    }
}
