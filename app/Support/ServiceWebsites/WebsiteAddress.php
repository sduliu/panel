<?php

namespace App\Support\ServiceWebsites;

use App\Support\Monitors\HostResolver;

final readonly class WebsiteAddress
{
    private function __construct(public string $url, public string $host) {}

    /** Nginx names may also be wildcards, patterns, IPs or placeholders. */
    public static function discovered(string $name): ?self
    {
        $host = self::hostname($name);
        if ($host === null || ! str_contains($host, '.') || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return null;
        }

        return new self('https://'.$host, $host);
    }

    public static function parse(string $url): ?self
    {
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return null;
        }
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        if (! in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || ! isset($parts['host'])) {
            return null;
        }
        $host = self::hostname($parts['host']);
        if ($host === null || ($parts['port'] ?? null) === 0) {
            return null;
        }
        $port = $parts['port'] ?? null;
        $authority = $port === null || $port === ($scheme === 'https' ? 443 : 80) ? $host : $host.':'.$port;
        $path = $parts['path'] ?? '';
        $url = $scheme.'://'.$authority.($path === '/' ? '' : $path);
        if (isset($parts['query'])) {
            $url .= '?'.$parts['query'];
        }
        if (isset($parts['fragment'])) {
            $url .= '#'.$parts['fragment'];
        }

        return new self($url, $host);
    }

    /** The HTTP target shared by website links and monitors excludes the browser fragment. */
    public static function target(string $normalizedUrl): string
    {
        return explode('#', $normalizedUrl, 2)[0];
    }

    private static function hostname(string $value): ?string
    {
        $host = strtolower(str_ends_with($value, '.') ? substr($value, 0, -1) : $value);
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $ip = substr($host, 1, -1);

            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '['.$ip.']' : null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $host;
        }
        if (preg_match('/[^\x00-\x7f]/', $host)) {
            $host = idn_to_ascii($host) ?: '';
        }
        // Browsers interpret a numeric final label as IPv4, including short and hex forms.
        if ($host === '' || str_ends_with($host, '.') || preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]*)$/i', $host)) {
            return null;
        }

        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false ? $host : null;
    }

    /** DNS is checked by MonitorSettings on submission, never while rendering a list. */
    public function publicCandidate(): bool
    {
        $ip = trim($this->host, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return HostResolver::publicIp($ip);
        }

        return str_contains($this->host, '.') && ! preg_match('/(?:^|\.)(?:localhost|local|internal|lan|home\.arpa|test|invalid|ts\.net)$/', $this->host);
    }
}
