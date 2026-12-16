<?php

namespace App\Jobs;

use App\Support\ServiceWebsites\WebsiteAddress;
use App\Support\ServiceWebsites\WebsiteIconFetcher;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

final class RefreshWebsiteIcon implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 35;

    public int $uniqueFor = 600;

    public int $tries = 1;

    public function __construct(public readonly string $origin) {}

    public function uniqueId(): string
    {
        return 'website-icon:'.hash('sha256', $this->origin);
    }

    /** @param array{url: string, host: string, canMonitor: bool} $link */
    public static function forLink(array $link): ?self
    {
        if (! $link['canMonitor'] || parse_url($link['url'], PHP_URL_PORT) !== null
            || $link['url'] === WebsiteAddress::parse((string) config('app.url'))?->url) {
            return null;
        }

        return new self(parse_url($link['url'], PHP_URL_SCHEME).'://'.$link['host']);
    }

    /**
     * @param  array<string, self>  $jobs
     * @return array<string, array{url: ?string, refresh: int}|null>
     */
    public static function refreshDue(array $jobs): array
    {
        $cached = Cache::many(array_keys($jobs));
        if (config('queue.default') !== 'sync') {
            $now = now()->timestamp;
            foreach ($jobs as $key => $job) {
                if (($cached[$key]['refresh'] ?? 0) <= $now) {
                    dispatch($job);
                }
            }
        }

        return $cached;
    }

    public function handle(WebsiteIconFetcher $fetcher): void
    {
        $key = $this->uniqueId();
        $cached = Cache::get($key);
        if (($cached['refresh'] ?? 0) > now()->timestamp) {
            return;
        }
        $icon = $fetcher->fetch($this->origin);
        Cache::put($key, [
            'url' => $icon ?? $cached['url'] ?? null,
            'refresh' => now()->addHours($icon ? 24 : 6)->timestamp,
        ], now()->addDays(7));
    }
}
