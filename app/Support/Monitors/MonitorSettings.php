<?php

namespace App\Support\Monitors;

use App\Models\Monitor;
use App\Models\Workspace;
use App\Support\Edition;
use App\Support\Machines\MachinePolicies;
use App\Support\ServiceWebsites\ServiceWebsites;
use App\Support\ServiceWebsites\TailscaleNetwork;
use App\Support\ServiceWebsites\WebsiteAddress;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MonitorSettings
{
    public function __construct(private readonly HostResolver $resolver) {}

    public static function limitReached(Workspace $workspace): ?string
    {
        $limit = $workspace->monitorLimit();
        if ($workspace->monitors()->count() < $limit) {
            return null;
        }

        if (Edition::selfHosted()) {
            return "This install allows {$limit} monitors per workspace. Remove one, or ask whoever runs this install to raise SERVEROS_SELF_HOSTED_MONITORS.";
        }

        return $limit === 0
            ? 'Choose a plan to add monitors.'
            : "Your plan includes {$limit} monitors. Remove one or upgrade to add more.";
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validate(array $input, Workspace $workspace, ?Monitor $current = null): array
    {
        $min = $workspace->minMonitorInterval();
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:80'],
            'type' => ['required', Rule::in(Monitor::TYPES)],
            'url' => ['nullable', 'required_if:type,http', 'string', 'max:2048', 'url:http,https'],
            'host' => ['nullable', 'required_if:type,tcp', 'string', 'max:255', 'regex:/^[A-Za-z0-9.:\-\[\]]+$/'],
            'port' => ['nullable', 'required_if:type,tcp', 'integer', 'between:1,65535'],
            'interval' => ['required', 'integer', Rule::in(Monitor::INTERVALS)],
            'timeout' => ['required', 'integer', 'between:2,30'],
            'expected_status' => ['nullable', 'integer', 'between:100,599'],
            'keyword' => ['nullable', 'string', 'max:200'],
            'machine_id' => ['nullable', 'integer', Rule::exists('machines', 'id')->where('workspace_id', $workspace->id)],
            'alerts' => ['required', 'boolean'],
            'local' => ['sometimes', 'boolean'],
            'probe_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ], [
            'url.url' => 'Enter a full address, starting with http:// or https://.',
            'host.regex' => 'Enter a hostname or an IP address.',
        ])->validate();

        if ($data['interval'] < $min) {
            throw ValidationException::withMessages(['interval' => (Edition::selfHosted() ? 'This install checks at most every ' : 'Your plan checks at most every ').($min >= 60 ? ($min / 60).' minutes' : "{$min} seconds").'.']);
        }

        $http = $data['type'] === 'http';
        $local = $current?->isLocal() ?? (bool) ($data['local'] ?? false);
        $uid = null;
        $probe = $current?->probe_machine_uid;
        if (isset($data['probe_id'])) {
            if (! $local) {
                throw ValidationException::withMessages(['probe_id' => __('Select a different Tailscale machine.')]);
            }
            if ($current !== null) {
                $sameProbe = $current->probe_machine_uid !== null
                    && $workspace->machines()->whereKey((int) $data['probe_id'])->where('uid', $current->probe_machine_uid)->exists();
                if (! $sameProbe) {
                    throw ValidationException::withMessages(['probe_id' => __('Select a different Tailscale machine.')]);
                }
            }
        }
        if ($local) {
            $address = $http ? WebsiteAddress::parse((string) $data['url']) : null;
            if (! $address || $address->publicCandidate() || ! Edition::selfHosted()
                || (int) $data['interval'] !== Monitor::LOCAL_INTERVAL || (int) $data['timeout'] !== 5
                || filled($data['keyword'] ?? null)) {
                throw ValidationException::withMessages(['url' => __('Select a private address discovered on this machine.')]);
            }
            $data['url'] = $address->url;
            if ($current !== null) {
                $currentMachineId = $current->machine_id !== null ? (int) $current->machine_id : null;
                $inputMachineId = isset($data['machine_id']) ? (int) $data['machine_id'] : null;
                if ($current->url !== $address->url || $currentMachineId !== $inputMachineId) {
                    throw ValidationException::withMessages(['url' => __('Select a private address discovered on this machine.')]);
                }
                $uid = $current->local_machine_uid;
            } elseif (($data['machine_id'] ?? null) !== null) {
                $machine = $workspace->countedMachines()->whereNull('disconnected_at')->whereKey($data['machine_id'])->first();
                if (! $machine?->uid || ! MachinePolicies::for($machine)->discovery
                    || ! ((new ServiceWebsites($machine))->directory()[$address->url]['link']['localCheck'] ?? false)) {
                    throw ValidationException::withMessages(['url' => __('Select a private address discovered on this machine.')]);
                }
                $uid = $machine->uid;
                if (isset($data['probe_id'])) {
                    $network = new TailscaleNetwork($workspace);
                    $source = (int) $data['probe_id'];
                    if (! $network->peer($source, $machine->id, $address->url)) {
                        throw ValidationException::withMessages(['probe_id' => __('Select a different Tailscale machine.')]);
                    }
                    $probe = $network->machines[$source]->uid;
                }
            } else {
                if (! isset($data['probe_id'])) {
                    throw ValidationException::withMessages(['probe_id' => __('Select a different Tailscale machine.')]);
                }
                $network = new TailscaleNetwork($workspace);
                $source = (int) $data['probe_id'];
                if (! isset($network->machines[$source])) {
                    throw ValidationException::withMessages(['probe_id' => __('Select a different Tailscale machine.')]);
                }
                if (! $network->tailnetPeer($source, $address->url)) {
                    throw ValidationException::withMessages(['url' => __('Select a Tailscale address reported by this probe machine.')]);
                }
                $probe = $network->machines[$source]->uid;
            }
        }
        $host = $http ? (string) parse_url((string) $data['url'], PHP_URL_HOST) : (string) $data['host'];
        if (! $local && $this->resolver->resolve($host) === []) {
            throw ValidationException::withMessages([$http ? 'url' : 'host' => filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false || $this->resolves($host)
                ? 'Private and internal addresses can’t be monitored from the panel.'
                : "Couldn’t find {$host} in DNS."]);
        }

        return [
            'name' => trim($data['name']),
            'type' => $data['type'],
            'url' => $http ? trim((string) $data['url']) : null,
            'host' => $http ? null : trim((string) $data['host']),
            'port' => $http ? null : (int) $data['port'],
            'interval_seconds' => (int) $data['interval'],
            'timeout_seconds' => min((int) $data['timeout'], (int) $data['interval']),
            'expected_status' => $http && isset($data['expected_status']) ? (int) $data['expected_status'] : null,
            'keyword' => $http && isset($data['keyword']) && trim($data['keyword']) !== '' ? trim($data['keyword']) : null,
            'machine_id' => $data['machine_id'] ?? null,
            'local_machine_uid' => $uid,
            'probe_machine_uid' => $probe,
            'alerts' => (bool) $data['alerts'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function update(Monitor $monitor, array $data): bool
    {
        $changedTarget = $data['type'] !== $monitor->type || $data['url'] !== $monitor->url
            || $data['host'] !== $monitor->host || $data['port'] !== $monitor->port;

        $monitor->fill($data);
        if ($changedTarget) {
            $monitor->forceFill(['failures' => 0, 'next_check_at' => now(), 'ssl_checked_at' => null, 'ssl_expires_at' => null, 'ssl_alerted_at' => null]);
        }
        $monitor->save();

        return $changedTarget;
    }

    public static function pause(Monitor $monitor, bool $paused): void
    {
        if ($paused) {
            $monitor->openIncident()->first()?->update(['resolved_at' => now()]);
            $monitor->forceFill(['paused' => true, 'status' => 'pending', 'failures' => 0, 'status_changed_at' => now()])->save();
        } else {
            $monitor->forceFill(['paused' => false, 'next_check_at' => $monitor->isLocal()
                ? now()->addSeconds(Monitor::LOCAL_INTERVAL + Monitor::LOCAL_GRACE) : now()])->save();
        }
    }

    private function resolves(string $host): bool
    {
        return (@dns_get_record($host, DNS_A | DNS_AAAA) ?: @gethostbynamel($host)) ? true : false;
    }
}
