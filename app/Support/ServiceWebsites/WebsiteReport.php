<?php

namespace App\Support\ServiceWebsites;

use App\Models\Machine;
use Illuminate\Support\Facades\Cache;

/**
 * Short-lived, machine-scoped routes reported by scripts/discover-websites.py.
 *
 * @phpstan-type Route array{container?: string, port?: int, title?: string, url: string, via: string, iconUrl?: string|null}
 */
final class WebsiteReport
{
    private static function key(Machine $machine): string
    {
        return "website-routes:{$machine->workspace_id}:{$machine->id}:{$machine->uid}";
    }

    public static function signingKey(Machine $machine): string
    {
        return hash_hmac('sha256', self::key($machine), app('encrypter')->getKey());
    }

    public static function collector(): string
    {
        return (string) file_get_contents(base_path('scripts/discover-websites.py'));
    }

    // The installer and enrolment handler independently derive this short-lived
    // claim. Only its hash is cached, and it cannot enrol another daemon.
    public static function offer(Machine $machine, string $token): void
    {
        $claim = hash('sha256', 'serveros-websites:'.$token);
        Cache::put('website-setup:'.hash('sha256', $claim), $machine->uid, now()->addMinutes(10));
    }

    public static function claim(string $claim): ?Machine
    {
        $key = 'website-setup:'.hash('sha256', $claim);
        $uid = Cache::lock($key.':lock', 5)->block(2, fn () => Cache::pull($key));

        return is_string($uid)
            ? Machine::where('uid', $uid)->whereNull('hosted_by')->whereNull('disconnected_at')->first()
            : null;
    }

    /** @param list<array{container?: string, port?: int, title?: string, url: string, via: string, icon?: string}> $routes */
    public static function replace(Machine $machine, int $at, array $routes): void
    {
        $key = self::key($machine);
        Cache::lock($key.':lock', 5)->block(2, function () use ($key, $at, $routes) {
            $previous = Cache::get($key);
            if ($at <= ($previous['at'] ?? 0)) {
                return;
            }
            $last = [];
            foreach ($previous['routes'] ?? [] as $route) {
                $last[self::backend($route)][$route['url']] = $route;
            }
            foreach ($routes as $index => $route) {
                $bytes = base64_decode($route['icon'] ?? '', true);
                unset($routes[$index]['icon']);
                $icon = $bytes !== false && $bytes !== '' && strlen($bytes) <= 65536
                    ? WebsiteIconImage::encode($bytes) : null;
                $prior = $last[self::backend($route)][$route['url']] ?? [];
                $routes[$index]['iconUrl'] = $icon ?? $prior['iconUrl'] ?? null;
                if (isset($prior['title'])) {
                    $routes[$index]['title'] ??= $prior['title'];
                }
            }
            Cache::put($key, compact('at', 'routes'), now()->addMinutes(20));
        });
    }

    /** @param Route $route */
    private static function backend(array $route): string
    {
        return $route['container'] ?? 'port:'.($route['port'] ?? 0);
    }

    /** @return array<string, list<Route>> */
    public static function byContainer(Machine $machine): array
    {
        $byContainer = [];
        if ($machine->uid !== null) {
            foreach (Cache::get(self::key($machine))['routes'] ?? [] as $route) {
                $byContainer[self::backend($route)][] = $route;
            }
        }

        return $byContainer;
    }
}
