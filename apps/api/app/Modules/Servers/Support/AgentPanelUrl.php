<?php

declare(strict_types=1);

namespace App\Modules\Servers\Support;

/**
 * The panel's address as agents use it.
 */
final readonly class AgentPanelUrl
{
    private string $url;

    public function __construct(string $url)
    {
        $this->url = rtrim($url, '/');
    }

    public function origin(): string
    {
        return $this->url;
    }

    /**
     * Agents refuse http, except on the same machine, for development.
     */
    public function isSecure(): bool
    {
        return str_starts_with($this->url, 'https://')
            || (str_starts_with($this->url, 'http://')
                && in_array(parse_url($this->url, PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true));
    }

    public function connectUrl(): string
    {
        // Makes https into wss, and http into ws.
        return 'ws'.substr($this->url, strlen('http')).'/agent/v1/connect';
    }
}
