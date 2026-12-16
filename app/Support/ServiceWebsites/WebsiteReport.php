<?php

namespace App\Support\ServiceWebsites;

use App\Models\Machine;
use Illuminate\Support\Facades\Cache;

/** Short-lived, machine-scoped routes reported by scripts/discover-websites.py. */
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

    /** @param list<array{container: string, url: string, via: string, icon?: string}> $routes */
    public static function replace(Machine $machine, int $at, array $routes): void
    {
        $key = self::key($machine);
        Cache::lock($key.':lock', 5)->block(2, function () use ($key, $at, $routes) {
            $previous = Cache::get($key);
            if ($at <= ($previous['at'] ?? 0)) {
                return;
            }
            $icons = [];
            foreach ($previous['routes'] ?? [] as $route) {
                $icons[$route['container']][$route['url']] = $route['iconUrl'] ?? null;
            }
            foreach ($routes as $index => $route) {
                $bytes = base64_decode($route['icon'] ?? '', true);
                unset($routes[$index]['icon']);
                $icon = $bytes !== false && $bytes !== '' && strlen($bytes) <= 65536
                    ? WebsiteIconImage::encode($bytes) : null;
                $routes[$index]['iconUrl'] = $icon ?? $icons[$route['container']][$route['url']] ?? null;
            }
            Cache::put($key, compact('at', 'routes'), now()->addMinutes(20));
        });
    }

    /** @return array<string, list<array{container: string, url: string, via: string, iconUrl?: string|null}>> */
    public static function byContainer(Machine $machine): array
    {
        $byContainer = [];
        if ($machine->uid !== null) {
            foreach (Cache::get(self::key($machine))['routes'] ?? [] as $route) {
                $byContainer[$route['container']][] = $route;
            }
        }

        return $byContainer;
    }
}
