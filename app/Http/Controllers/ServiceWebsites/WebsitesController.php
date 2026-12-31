<?php

namespace App\Http\Controllers\ServiceWebsites;

use App\Jobs\RefreshWebsiteIcon;
use App\Models\Activity;
use App\Models\Machine;
use App\Models\MonitorCheck;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Deploys\ServiceLabels;
use App\Support\Edition;
use App\Support\ServiceWebsites\ServiceWebsites;
use App\Support\ServiceWebsites\TailscaleNetwork;
use App\Support\ServiceWebsites\WebsiteAddress;
use App\Support\ServiceWebsites\WebsiteIconImage;
use App\Support\ServiceWebsites\WebsiteMonitors;
use App\Support\Traffic\ExistingSites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class WebsitesController
{
    public function __invoke(Workspace $workspace): Response
    {
        $machines = $workspace->countedMachines()->orderBy('name')->orderBy('id')->get();

        return Inertia::render('workspace/Websites', [
            'workspace' => $workspace->toPageProps(),
            'machines' => fn () => $machines->map(fn (Machine $machine) => [
                'id' => $machine->id, 'name' => $machine->name, 'online' => $machine->isOnline(),
            ]),
            'canManage' => Gate::allows('manageMachines', $workspace),
            'tailscale' => Edition::selfHosted() && Gate::allows('manageMachines', $workspace),
            'websites' => fn () => $this->rows($workspace, $machines),
            'websiteMonitorSettings' => fn () => WebsiteMonitors::settings($workspace),
        ]);
    }

    public function tailscale(Workspace $workspace): Response
    {
        abort_unless(Edition::selfHosted(), 404);
        Gate::authorize('manageMachines', $workspace);
        $network = new TailscaleNetwork($workspace);
        $devices = $network->devices();
        $devicesById = array_column($devices, null, 'id');
        $sources = [];
        $sourcesByUid = [];
        foreach ($network->machines as $machine) {
            $sources[$machine->id] = ['id' => $machine->id, 'name' => $machine->name];
            if ($machine->uid !== null) {
                $sourcesByUid[$machine->uid] = $machine;
            }
        }
        $allMonitors = $workspace->monitors()->whereNotNull('probe_machine_uid')
            ->addSelect(['last_code' => MonitorCheck::select('status_code')
                ->whereColumn('monitor_id', 'monitors.id')->latest('id')->limit(1)])
            ->get();
        $monitors = $allMonitors->filter(fn ($monitor) => $monitor->machine_id !== null || $monitor->local_machine_uid !== null)
            ->keyBy(fn ($monitor) => $monitor->probe_machine_uid.':'.$monitor->machine_id.':'.$monitor->url);
        $targets = [];
        foreach ($this->rows($workspace, $network->machines) as $row) {
            if (! ($row['localCheck'] ?? false)) {
                continue;
            }
            $probes = [];
            foreach ($network->machines as $source) {
                if ($network->peer($source->id, $row['machineId'], $row['url']) === null) {
                    continue;
                }
                $monitor = $monitors->get($source->uid.':'.$row['machineId'].':'.$row['url']);
                $probes[] = [
                    'id' => $source->id,
                    'monitor' => $monitor ? WebsiteMonitors::summary($workspace, $monitor) : null,
                    'code' => $monitor?->getAttribute('last_code'),
                    'checked' => $monitor?->last_checked_at?->toIso8601String(),
                ];
            }
            if ($probes !== []) {
                $targets[] = [
                    ...array_intersect_key($row, array_flip(['name', 'machineId', 'machineName', 'url', 'host', 'source', 'canMonitor', 'localCheck'])),
                    'probes' => $probes,
                ];
            }
        }
        foreach ($allMonitors as $monitor) {
            if ($monitor->machine_id !== null || $monitor->local_machine_uid !== null || ! $monitor->url) {
                continue;
            }
            $source = $monitor->probe_machine_uid !== null ? ($sourcesByUid[$monitor->probe_machine_uid] ?? null) : null;
            if (! $source) {
                continue;
            }
            $peerId = $network->tailnetPeer($source->id, $monitor->url);
            $host = (string) parse_url($monitor->url, PHP_URL_HOST);
            $peerName = ($peerId !== null ? ($devicesById[$peerId]['name'] ?? null) : null) ?: $host;
            $targets[] = [
                'name' => $monitor->name,
                'machineId' => null,
                'machineName' => $peerName,
                'url' => $monitor->url,
                'host' => $host,
                'source' => 'manual',
                'canMonitor' => false,
                'localCheck' => true,
                'probes' => [[
                    'id' => $source->id,
                    'monitor' => WebsiteMonitors::summary($workspace, $monitor),
                    'code' => $monitor->getAttribute('last_code'),
                    'checked' => $monitor->last_checked_at?->toIso8601String(),
                ]],
            ];
        }

        return Inertia::render('workspace/Tailscale', [
            'workspace' => $workspace->toPageProps(),
            'devices' => $devices,
            'sources' => array_values($sources),
            'targets' => $targets,
            'websiteMonitorSettings' => WebsiteMonitors::settings($workspace),
        ]);
    }

    #[Audited]
    public function save(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate([
            'machineId' => ['required', 'integer'],
            'action' => ['required', 'in:add,edit,remove'],
            'url' => ['required', 'string', 'max:2048', 'url:http,https'],
            'name' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $address = WebsiteAddress::parse($data['url']);
        if ($address === null) {
            throw ValidationException::withMessages(['url' => __('Enter a valid website URL.')]);
        }
        $target = WebsiteAddress::target($address->url);
        DB::transaction(function () use ($workspace, $data, $address, $target) {
            $machine = $workspace->countedMachines()->lockForUpdate()->findOrFail((int) $data['machineId']);
            $entries = $machine->website_directory ?? [];
            $current = $entries[$target] ?? null;
            $add = $data['action'] === 'add';
            $exists = isset((new ServiceWebsites($machine))->directory()[$target]);
            if ($add && $exists) {
                throw ValidationException::withMessages(['url' => __('This website is already listed on this machine.')]);
            }
            abort_unless($add || $exists, 404);
            $entry = [
                'url' => $address->url,
                'name' => $data['name'] ?? null,
                'note' => $data['note'] ?? null,
                'standalone' => $add || ($current['standalone'] ?? false),
            ];
            if ($data['action'] === 'remove') {
                abort_unless($current['standalone'] ?? false, 422);
                unset($entries[$target]);
            } elseif (! $entry['standalone'] && $entry['name'] === null && $entry['note'] === null) {
                unset($entries[$target]);
            } else {
                $entries[$target] = $entry;
            }
            if ($entries === ($machine->website_directory ?? [])) {
                AuditContext::nothingChanged();

                return;
            }
            $machine->forceFill(['website_directory' => $entries ?: null])->save();
            Activity::record($workspace, 'service.links', $address->host, $machine);
        }, attempts: 3);

        return response()->json(['saved' => true]);
    }

    /**
     * @param  iterable<Machine>  $machines
     * @return list<array<string, mixed>>
     */
    private function rows(Workspace $workspace, iterable $machines): array
    {
        $monitors = new WebsiteMonitors($workspace);
        $rows = [];
        $icons = [];
        $keys = [];
        $containerRows = [];
        $panel = WebsiteAddress::parse((string) config('app.url'));
        foreach ($machines as $machine) {
            foreach ((new ServiceWebsites($machine))->directory() as $target => $row) {
                $service = $row['service'];
                $entry = $machine->website_directory[$target] ?? null;
                $key = isset($service['app']) ? 'app:'.$service['app'] : ($service['key'] ?? null);
                // A shared proxy can serve unrelated sites. Group only aliases of the same backend endpoint.
                $backend = $service !== null && $row['rank'] > 0 && ! ($entry['standalone'] ?? false)
                    && ($row['link']['source'] === 'discovered' || ExistingSites::serverOf($service) === null);
                $url = $backend ? parse_url($target) : null;
                $group = isset($url['scheme']) ? json_encode([
                    $machine->id, $key, $row['link']['canMonitor'], $url['scheme'], $url['port'] ?? null,
                    $url['path'] ?? '', $url['query'] ?? null,
                ], JSON_THROW_ON_ERROR) : null;
                $link = $row['link'];
                if ($backend && ExistingSites::containerOf($service) !== null && $link['source'] === 'discovered'
                    && ! isset($url['path']) && ! isset($url['query'])) {
                    $group = json_encode([$machine->id, $key, 'container'], JSON_THROW_ON_ERROR);
                }
                $icon = ($backend ? $service['icon'] : null) ?? $link['iconUrl'] ?? null;
                // A tunnel can resolve the panel's own hostname to a private Docker address.
                if ($icon === null && $target === $panel?->url) {
                    $icon = WebsiteIconImage::encode((string) file_get_contents(public_path('favicon.ico')));
                }
                $image = preg_split('/[:@]/', basename((string) ($service['details']['image'] ?? '')))[0] ?? '';
                $name = $row['name'];
                if ($backend && ! isset($service['label']) && $link['source'] === 'discovered') {
                    $name = match (strtolower($name)) {
                        'sub2api' => 'Sub2API',
                        'homarr' => 'Homarr',
                        'uptime-kuma' => 'Uptime Kuma',
                        'serverkit-panel' => 'ServerKit',
                        'cpa-cliproxyapi' => 'CLIProxyAPI',
                        'cpa-manager-plus' => 'CPA Manager Plus',
                        'octopus' => 'Octopus',
                        'resin' => 'Resin',
                        'komari' => 'Komari',
                        'alist' => 'AList',
                        'mcphub' => 'MCPHub',
                        'kavita' => 'Kavita',
                        'homepage' => 'Homepage',
                        'paseo' => 'Paseo',
                        'ops-portal' => 'Ops Portal',
                        'kiro-rs' => 'Kiro RS',
                        default => match (preg_replace('/-(app|web|frontend)-\d+$/', '', strtolower($name))) {
                            'subboost' => 'SubBoost',
                            'aihot' => 'AIHot',
                            default => $name,
                        },
                    };
                    $name = match ($image) {
                        'serveros-panel' => 'ServerOS',
                        'komari' => 'Komari',
                        'cpa-manager-plus' => 'CPA Manager Plus',
                        'cli-proxy-api' => 'CLIProxyAPI',
                        default => $name,
                    };
                }
                if ($icon === null && ($job = RefreshWebsiteIcon::forLink($link)) !== null) {
                    $keys[count($rows)] = $job->uniqueId();
                    $icons[$job->uniqueId()] = $job;
                }
                if ($backend && ExistingSites::containerOf($service) !== null && $target !== $panel?->url
                    && $link['source'] === 'discovered' && ! isset($url['path'])) {
                    $containerRows[$machine->id.':'.$key][] = count($rows);
                }
                $rows[] = [
                    ...$monitors->forLinks([$row['link']], $machine->id)[0],
                    'isApi' => $image === 'cli-proxy-api',
                    'domainGroup' => $group,
                    'iconUrl' => $icon,
                    'iconPending' => false,
                    'machineId' => $machine->id,
                    'machineName' => $machine->name,
                    'name' => $entry['name'] ?? $name,
                    'customName' => $entry['name'] ?? null,
                    'note' => $entry['note'] ?? null,
                    'standalone' => $entry['standalone'] ?? false,
                    'serviceName' => $service === null ? null : ServiceLabels::display($machine, $service),
                    'serviceHref' => $key === null ? null : route('workspace.machines.services.show', ['workspace' => $workspace->slug, 'machine' => $machine->id, 'service' => $key]),
                ];
            }
        }

        $cached = RefreshWebsiteIcon::refreshDue($icons);
        $async = config('queue.default') !== 'sync';
        foreach ($keys as $index => $key) {
            $rows[$index]['iconUrl'] = $cached[$key]['url'] ?? null;
            $rows[$index]['iconPending'] = $async && ! isset($cached[$key]);
        }
        // Only borrow a single unambiguous image from the opposite side of the same container.
        foreach ($containerRows as $indices) {
            if (count($indices) < 2) {
                continue;
            }
            $images = [];
            foreach ($indices as $index) {
                if (isset($rows[$index]['iconUrl'])) {
                    $images[(int) $rows[$index]['canMonitor']][] = $rows[$index]['iconUrl'];
                }
            }
            $images = array_map('array_unique', $images);
            foreach ($indices as $index) {
                $fallbacks = $images[(int) ! $rows[$index]['canMonitor']] ?? [];
                if (count($fallbacks) === 1 && ! isset($rows[$index]['iconUrl'])) {
                    $rows[$index]['iconUrl'] = $fallbacks[0];
                    $rows[$index]['iconPending'] = false;
                }
            }
        }

        return $rows;
    }
}
