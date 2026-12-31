<?php

namespace App\Support\ServiceWebsites;

use App\Models\Machine;
use App\Models\Monitor;
use App\Models\TailscaleDevice;
use App\Models\Workspace;
use App\Support\Machines\MachinePolicies;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Each collector puts its own device first. Only that machine can attest to
 * its version, website routes and identity as a monitoring endpoint.
 *
 * @phpstan-type Device array{id:string,name:string,dns:?string,owner:?string,os:?string,ips:list<string>,online:bool,lastSeen:?string,subnets:list<string>,version:?string}
 */
final class TailscaleNetwork
{
    private const array TAILSCALE_SUBNETS = ['100.64.0.0/10', 'fd7a:115c:a1e0::/48'];

    /** @var array<int,Machine> */
    public array $machines = [];

    /** @var array<int,array<string,Device>> */
    private array $views = [];

    /** @var array<int,int> */
    private array $times = [];

    /** @var array<int,array<string,array<string,mixed>>> */
    private array $directories = [];

    public function __construct(private readonly Workspace $workspace)
    {
        foreach ($workspace->countedMachines()->whereNull('disconnected_at')->whereNotNull('uid')->orderBy('name')->get() as $machine) {
            $snapshot = Cache::get(self::key($machine));
            if (empty($snapshot['nodes']) || ! MachinePolicies::for($machine)->discovery) {
                continue;
            }
            $this->machines[$machine->id] = $machine;
            $this->views[$machine->id] = array_column($snapshot['nodes'], null, 'id');
            $this->times[$machine->id] = $snapshot['at'];
        }
    }

    private static function key(Machine $machine): string
    {
        return "tailscale:{$machine->workspace_id}:{$machine->id}:{$machine->uid}";
    }

    /** @param array<string,mixed> $body */
    public static function receive(Machine $machine, array $body): void
    {
        $data = Validator::make($body, [
            'at' => ['required', 'integer'],
            'nodes' => ['present', 'array', 'list', 'max:256'],
            'nodes.*' => ['array:id,name,dns,owner,os,ips,online,lastSeen,subnets,version'],
            'nodes.*.id' => ['required', 'string', 'max:100', 'distinct'],
            'nodes.*.name' => ['required', 'string', 'max:255'],
            'nodes.*.dns' => ['present', 'nullable', 'string', 'max:255'],
            'nodes.*.owner' => ['present', 'nullable', 'string', 'max:255'],
            'nodes.*.os' => ['present', 'nullable', 'string', 'max:100'],
            'nodes.*.ips' => ['present', 'array', 'list', 'max:8'],
            'nodes.*.ips.*' => ['ip'],
            'nodes.*.online' => ['required', 'boolean'],
            'nodes.*.lastSeen' => ['present', 'nullable', 'date'],
            'nodes.*.subnets' => ['present', 'array', 'list', 'max:32'],
            'nodes.*.subnets.*' => ['string', 'max:64'],
            'nodes.*.version' => ['present', 'nullable', 'string', 'max:64'],
        ])->validate();
        abort_if(abs(now()->timestamp - $data['at']) > 120, 403);
        $key = self::key($machine);
        Cache::lock($key.':lock', 5)->block(2, function () use ($key, $data) {
            if ($data['at'] > (Cache::get($key)['at'] ?? 0)) {
                Cache::put($key, $data, now()->addMinutes(15));
            }
        });
    }

    /** @return list<array<string,mixed>> */
    public function devices(): array
    {
        $devices = [];
        $times = $this->times;
        arsort($times);
        foreach ($times as $source => $at) {
            foreach ($this->views[$source] as $id => $device) {
                $isSelf = $id === array_key_first($this->views[$source]);
                $devices[$id] ??= [...$device, 'version' => null, 'machineId' => null, 'reportedAt' => $at];
                if ($isSelf) {
                    $devices[$id]['machineId'] = $source;
                    $devices[$id]['version'] = $device['version'];
                }
            }
        }

        $versions = TailscaleDevice::whereIn('device_id', array_keys($devices))
            ->whereIn('integration_id', $this->workspace->integrations()->select('id'))
            ->whereNotNull('client_version')->orderBy('synced_at')->pluck('client_version', 'device_id');
        foreach ($versions as $id => $version) {
            $devices[$id]['version'] ??= $version;
        }

        return array_values($devices);
    }

    /** @return array<string,array<string,mixed>> */
    public function directory(int $id): array
    {
        return $this->directories[$id] ??= (new ServiceWebsites($this->machines[$id]))->directory();
    }

    public function peer(int $source, int $target, string $url): ?string
    {
        if ($source === $target || ! isset($this->views[$source], $this->views[$target])) {
            return null;
        }
        $own = reset($this->views[$target]);
        if (! $own) {
            return null;
        }
        $peer = $this->views[$source][$own['id']] ?? null;
        $address = WebsiteAddress::parse($url);
        if (! $peer || ! $address || $peer['id'] === array_key_first($this->views[$source])
            || ! ($this->directory($target)[$url]['link']['localCheck'] ?? false)) {
            return null;
        }
        $host = trim($address->host, '[]');
        if (($host === $own['dns'] && $host === $peer['dns'] && str_ends_with($host, '.ts.net'))
            || (in_array($host, $own['ips'], true) && in_array($host, $peer['ips'], true))) {
            return $peer['id'];
        }

        return null;
    }

    public static function isTailscaleIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false
            && IpUtils::checkIp($ip, self::TAILSCALE_SUBNETS);
    }

    public function tailnetPeer(int $source, string $url): ?string
    {
        if (! isset($this->views[$source])) {
            return null;
        }
        $address = WebsiteAddress::parse($url);
        if (! $address || $address->publicCandidate()
            || parse_url($address->url, PHP_URL_QUERY) !== null
            || parse_url($address->url, PHP_URL_FRAGMENT) !== null) {
            return null;
        }
        $selfId = array_key_first($this->views[$source]);
        $scheme = strtolower((string) parse_url($address->url, PHP_URL_SCHEME));
        $host = trim($address->host, '[]');
        foreach ($this->views[$source] as $id => $peer) {
            if ($id === $selfId) {
                continue;
            }
            $ips = array_values(array_filter($peer['ips'], self::isTailscaleIp(...)));
            if ($ips === []) {
                continue;
            }
            if (($scheme === 'https' && $peer['dns'] !== null && $host === $peer['dns'] && str_ends_with($host, '.ts.net'))
                || (self::isTailscaleIp($host) && in_array($host, $ips, true))) {
                return $peer['id'];
            }
        }

        return null;
    }

    /** @return array<int,array{id:int,url:string,peer:string}> */
    public function tasks(Machine $source): array
    {
        $tasks = [];
        $monitors = Monitor::query()->where('workspace_id', $source->workspace_id)
            ->where('probe_machine_uid', $source->uid)->where('paused', false)->where('type', 'http')->get();
        foreach ($monitors as $monitor) {
            if (! $monitor->url) {
                continue;
            }
            if ($monitor->machine_id === null && $monitor->local_machine_uid === null) {
                $peer = $this->tailnetPeer($source->id, $monitor->url);
            } else {
                $target = $monitor->machine_id !== null ? ($this->machines[$monitor->machine_id] ?? null) : null;
                if (! $target || $monitor->local_machine_uid !== $target->uid) {
                    continue;
                }
                $peer = $this->peer($source->id, $target->id, $monitor->url);
            }
            if ($peer !== null) {
                $tasks[$monitor->id] = ['id' => $monitor->id, 'url' => $monitor->url, 'peer' => $peer];
            }
        }

        return $tasks;
    }
}
