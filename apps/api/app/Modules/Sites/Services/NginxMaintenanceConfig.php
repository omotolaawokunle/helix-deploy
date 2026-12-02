<?php

declare(strict_types=1);

namespace App\Modules\Sites\Services;

use RuntimeException;

/**
 * Turns any site's nginx config into one that answers with a maintenance page, whatever
 * runs behind it. The rest of the config is kept, so names, certificates and hand edits
 * stay as they are, and people with the preview cookie still get the real site.
 */
final class NginxMaintenanceConfig
{
    public const COOKIE = 'helix_preview';

    /** Status codes nobody uses, to jump from server level to a named location. */
    private const DOWN = 598;

    private const PREVIEW = 597;

    public function wrap(string $config, string $secret, string $message, bool $https): string
    {
        $block = $this->block($secret, $message, $https);

        // `server {` opens a site; `server 10.0.0.1;` inside an upstream has no brace.
        $wrapped = preg_replace_callback(
            '/^([ \t]*server\s*\{)/m',
            static fn (array $match): string => $match[1]."\n".$block,
            $config,
            -1,
            $count,
        );

        if ($count === 0 || ! is_string($wrapped)) {
            throw new RuntimeException('The nginx config of this site has no server block, so maintenance mode cannot be added to it.');
        }

        return $wrapped;
    }

    private function block(string $secret, string $message, bool $https): string
    {
        if (preg_match('/^[a-f0-9]{32,64}$/D', $secret) !== 1) {
            throw new RuntimeException('Invalid preview secret.');
        }

        $cookie = self::COOKIE;
        $secure = $https ? '; Secure' : '';
        $down = self::DOWN;
        $preview = self::PREVIEW;
        $page = $this->page($message);

        return <<<NGINX
    # HelixDeploy maintenance mode (this copy is replaced; edit the site's own config)
    set \$helix_down 1;
    if (\$cookie_{$cookie} = "{$secret}") { set \$helix_down 0; }
    if (\$uri ~ "^/\\.well-known/acme-challenge/") { set \$helix_down 0; }
    if (\$arg_{$cookie} = "{$secret}") { return {$preview}; }
    if (\$helix_down) { return {$down}; }
    error_page {$preview} = @helix_preview;
    error_page {$down} = @helix_maintenance;
    location @helix_preview {
        add_header Set-Cookie "{$cookie}={$secret}; Path=/; Max-Age=86400; HttpOnly; SameSite=Lax{$secure}" always;
        add_header Cache-Control "no-store" always;
        return 302 /;
    }
    location @helix_maintenance {
        types { }
        default_type "text/html; charset=utf-8";
        add_header Retry-After 300 always;
        add_header Cache-Control "no-store" always;
        return 503 "{$page}";
    }

NGINX;
    }

    /**
     * One nginx string: no double quotes, backslashes or dollar signs, and under the 4096
     * bytes nginx allows for a parameter.
     */
    private function page(string $message): string
    {
        $text = nl2br(htmlspecialchars(trim($message), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
        $text = str_replace(['\\', '$', "\r", "\n"], ['&#92;', '&#36;', '', ''], $text);

        return "<!doctype html><html lang='en'><head><meta charset='utf-8'>"
            ."<meta name='viewport' content='width=device-width,initial-scale=1'><meta name='robots' content='noindex'>"
            .'<title>Down for maintenance</title><style>:root{color-scheme:light dark}'
            .'body{margin:0;min-height:100vh;display:grid;place-items:center;font:16px/1.6 system-ui,sans-serif}'
            .'main{max-width:32rem;padding:2rem}h1{font-size:1.5rem;margin:0 0 .5rem}p{margin:0;opacity:.75}</style></head>'
            ."<body><main><h1>Down for maintenance</h1><p>{$text}</p></main></body></html>";
    }
}
