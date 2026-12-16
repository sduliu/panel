<?php

namespace App\Jobs;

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
