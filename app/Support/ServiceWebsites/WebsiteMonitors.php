<?php

namespace App\Support\ServiceWebsites;

use App\Models\Monitor;
use App\Models\Workspace;
use App\Support\Monitors\MonitorSettings;
use Illuminate\Support\Facades\Gate;

/**
 * @phpstan-import-type Website from ServiceWebsites
 *
 * @phpstan-type Summary array{id: int, name: string, status: string, paused: bool, lastResponseMs: int|null, machineId: int|null, href: string}
 */
final class WebsiteMonitors
{
    /** @var array<string, Monitor> */
    private array $first = [];

    /** @var array<int, array<string, Monitor>> */
    private array $machines = [];

    public function __construct(private readonly Workspace $workspace)
    {
        $monitors = $workspace->monitors()->where('type', 'http')->orderBy('id')
            ->get(['id', 'machine_id', 'name', 'url', 'status', 'paused', 'last_response_ms']);
        foreach ($monitors as $monitor) {
            $address = WebsiteAddress::parse((string) $monitor->url);
            if ($address !== null) {
                $target = self::target($address->url);
                $this->first[$target] ??= $monitor;
                if ($monitor->machine_id !== null) {
                    $this->machines[$monitor->machine_id][$target] ??= $monitor;
                }
            }
        }
    }

    /** A fragment stays in the browser and never reaches an HTTP monitor. */
    private static function target(string $url): string
    {
        return explode('#', $url, 2)[0];
    }

    public function find(string $normalizedUrl, ?int $machineId): ?Monitor
    {
        $target = self::target($normalizedUrl);

        if ($machineId !== null && isset($this->machines[$machineId][$target])) {
            return $this->machines[$machineId][$target];
        }

        return $this->first[$target] ?? null;
    }

    /**
     * @param  list<Website>  $links
     * @return list<array<string, mixed>>
     */
    public function forLinks(array $links, int $machineId): array
    {
        return array_map(function (array $link) use ($machineId) {
            $monitor = $this->find($link['url'], $machineId);

            return [...$link, 'monitor' => $monitor === null ? null : self::summary($this->workspace, $monitor)];
        }, $links);
    }

    /** @return Summary */
    public static function summary(Workspace $workspace, Monitor $monitor): array
    {
        return [
            'id' => $monitor->id,
            'name' => $monitor->name,
            'status' => $monitor->paused ? 'paused' : $monitor->status,
            'paused' => $monitor->paused,
            'lastResponseMs' => $monitor->last_response_ms,
            'machineId' => $monitor->machine_id,
            'href' => $workspace->url('/monitors/'.$monitor->id),
        ];
    }

    /** @return array{canCreate: bool, interval: int} */
    public static function settings(Workspace $workspace): array
    {
        $minimum = max(60, $workspace->minMonitorInterval());
        $intervals = array_filter(Monitor::INTERVALS, fn (int $seconds) => $seconds >= $minimum);

        return [
            'canCreate' => $intervals !== [] && Gate::allows('manageMachines', $workspace) && MonitorSettings::limitReached($workspace) === null,
            'interval' => $intervals === [] ? $minimum : min($intervals),
        ];
    }
}
