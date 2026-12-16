<?php

namespace App\Support\ServiceWebsites;

use App\Sso\SsoHttp;
use App\Support\Monitors\HostResolver;
use DOMDocument;
use Generator;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Http;
use Throwable;

final class WebsiteIconFetcher
{
    private const int MAX_BYTES = 262144;

    public function __construct(private readonly HostResolver $resolver) {}

    public function fetch(string $origin): ?string
    {
        $remaining = 7;
        $page = $this->download($origin.'/', $remaining);
        foreach ($this->candidates($origin, $page, $remaining) as $url) {
            if (str_starts_with($url, 'data:image/')) {
                $parts = explode(',', $url, 2);
                if (! isset($parts[1])) {
                    continue;
                }
                $bytes = str_ends_with($parts[0], ';base64') ? base64_decode($parts[1], true) : rawurldecode($parts[1]);
            } else {
                $bytes = $this->download($url, $remaining)['body'] ?? null;
            }
            if (is_string($bytes) && $bytes !== '') {
                $icon = WebsiteIconImage::encode($bytes);
                if ($icon !== null) {
                    return $icon;
                }
            }
        }

        return null;
    }

    /**
     * @param  array{url: string, body: string}|null  $page
     * @return Generator<int, string>
     */
    private function candidates(string $origin, ?array $page, int &$remaining): Generator
    {
        $fallback = $origin.'/favicon.ico';
        $html = $page['body'] ?? '';
        if ($page === null || ! str_contains(strtolower($html), '<link')) {
            yield $fallback;

            return;
        }
        $url = $page['url'];
        $doc = new DOMDocument;
        @$doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $base = $doc->getElementsByTagName('base')->item(0)?->getAttribute('href');
        if ($base) {
            $url = self::absolute($url, $base) ?? $url;
        }
        $icons = [];
        $manifest = null;
        foreach ($doc->getElementsByTagName('link') as $link) {
            $rel = strtolower($link->getAttribute('rel'));
            $href = trim($link->getAttribute('href'));
            if ($rel === 'manifest') {
                $manifest ??= self::absolute($url, $href);
            }
            if (! preg_match('/(?:^|\s)(icon|apple-touch-icon(?:-precomposed)?)(?:\s|$)/', $rel, $match)) {
                continue;
            }
            $source = str_starts_with($href, 'data:image/') ? $href : self::absolute($url, $href);
            if ($source !== null) {
                $icons[$source] = $match[1] !== 'icon' ? 2 : (str_contains($link->getAttribute('sizes'), '32x32') ? 0 : 1);
            }
        }
        asort($icons);

        $primary = array_slice(array_keys($icons), 0, 3);
        yield from $primary;
        if ($manifest !== null) {
            $file = $this->download($manifest, $remaining);
            if ($file !== null) {
                $entries = json_decode($file['body'], true, 16)['icons'] ?? [];
                foreach (is_array($entries) ? $entries : [] as $entry) {
                    if (is_string($entry['src'] ?? null) && ($src = self::absolute($file['url'], $entry['src']))) {
                        yield $src;
                        break;
                    }
                }
            }
        }
        if (! in_array($fallback, $primary, true)) {
            yield $fallback;
        }
    }

    private static function absolute(string $base, string $href): ?string
    {
        if ($href === '' || strlen($href) > 2048) {
            return null;
        }
        try {
            return (string) UriResolver::resolve(new Uri($base), new Uri($href))->withFragment('');
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** @return array{url: string, body: string}|null */
    private function download(string $url, int &$remaining): ?array
    {
        for ($hop = 0; $hop <= 3 && $remaining > 0; $hop++) {
            $remaining--;
            $address = WebsiteAddress::parse($url);
            if (! $address?->publicCandidate() || parse_url($url, PHP_URL_PORT) !== null) {
                return null;
            }
            $host = $address->host;
            $ips = $this->resolver->resolve($host);
            if ($ips === [] || array_filter($ips, fn ($ip) => ! SsoHttp::isPublic($ip))) {
                return null;
            }
            $ip = str_contains($ips[0], ':') ? "[{$ips[0]}]" : $ips[0];
            $port = str_starts_with($address->url, 'https://') ? 443 : 80;
            $url = $address->url;
            try {
                $response = Http::connectTimeout(2)->timeout(4)->withoutRedirecting()
                    ->withHeaders(['Range' => 'bytes=0-'.(self::MAX_BYTES - 1), 'Accept-Encoding' => 'identity'])
                    ->withOptions([
                        'proxy' => ['no' => ['*']],
                        'decode_content' => false,
                        'curl' => [CURLOPT_RESOLVE => [trim($host, '[]').":{$port}:{$ip}"]],
                        'progress' => static fn ($total, $bytes) => $total > self::MAX_BYTES || $bytes > self::MAX_BYTES,
                    ])->get($url);
            } catch (Throwable) {
                return null;
            }
            if ($response->redirect()) {
                $next = self::absolute($url, $response->header('Location'));
                if ($next === null) {
                    return null;
                }
                $url = $next;

                continue;
            }
            if (! $response->successful() || strlen($response->body()) > self::MAX_BYTES) {
                return null;
            }

            return ['url' => $url, 'body' => $response->body()];
        }

        return null;
    }
}
