<?php

namespace App\Http\Controllers\ServiceWebsites;

use App\Jobs\RefreshWebsiteIcon;
use App\Models\Machine;
use App\Models\Monitor;
use App\Support\Edition;
use App\Support\Machines\MachinePolicies;
use App\Support\Monitors\MonitorRunner;
use App\Support\Monitors\ProbeResult;
use App\Support\ServiceWebsites\ServiceWebsites;
use App\Support\ServiceWebsites\TailscaleNetwork;
use App\Support\ServiceWebsites\WebsiteAddress;
use App\Support\ServiceWebsites\WebsiteReport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

final class WebsiteReportController
{
    public function setup(Request $request): JsonResponse|Response
    {
        abort_unless(Edition::selfHosted(), 404);
        $claim = $request->getContent();
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $claim) === 1, 403);
        $machine = WebsiteReport::claim($claim);
        abort_unless($machine !== null, 403);
        if (! MachinePolicies::for($machine)->discovery) {
            return response()->noContent();
        }

        return response()->json([
            'endpoint' => rtrim((string) config('daemon.panel_url'), '/').'/api/website-reports/'.$machine->uid,
            'key' => WebsiteReport::signingKey($machine),
        ])->header('Cache-Control', 'no-store');
    }

    public function __invoke(Request $request, string $uid): Response
    {
        abort_unless(Edition::selfHosted(), 404);
        $body = $request->getContent();
        // Leave the original 64 KiB route budget available alongside local icons.
        abort_if(strlen($body) > 65536 + 262144, 413);
        $machine = Machine::where('uid', $uid)->whereNull('hosted_by')->whereNull('disconnected_at')->first();
        abort_unless($machine && hash_equals(
            hash_hmac('sha256', $body, WebsiteReport::signingKey($machine)),
            (string) $request->header('X-Website-Signature'),
        ), 403);

        // Validate only the signed body, never query string parameters.
        if ($request->json()->has('nodes')) {
            if (! MachinePolicies::for($machine)->discovery || ! $machine->workspace->isActive()) {
                return response()->noContent();
            }
            TailscaleNetwork::receive($machine, $request->json()->all());
            $tasks = (new TailscaleNetwork($machine->workspace))->tasks($machine);
            if ($tasks === []) {
                return response()->noContent();
            }
            $json = json_encode(array_values($tasks), JSON_THROW_ON_ERROR);
            $signature = hash_hmac('sha256', "probes\n".hash('sha256', $body)."\n".$json, WebsiteReport::signingKey($machine));

            return response($json, 200, ['Content-Type' => 'application/json', 'X-Website-Probes' => $signature, 'Cache-Control' => 'no-store']);
        }
        if ($request->json()->has('checks')) {
            return $this->checks($machine, $request);
        }
        $data = Validator::make($request->json()->all(), [
            'at' => ['required', 'integer'],
            'routes' => ['present', 'array', 'list', 'max:256'],
            'routes.*' => ['array:container,port,title,url,via,icon'],
            'routes.*.container' => ['required_without:routes.*.port', 'string', 'max:255', 'regex:/^[a-zA-Z0-9_.-]+$/D'],
            'routes.*.port' => ['integer', 'between:1,65535', 'prohibits:routes.*.container'],
            'routes.*.title' => ['string', 'max:80'],
            'routes.*.url' => ['required', 'string', 'max:1024', 'not_regex:/[?#]/'],
            'routes.*.via' => ['required', 'in:docker,tailscale,cloudflare'],
            'routes.*.icon' => ['sometimes', 'string', 'max:87384'],
        ])->validate();
        abort_if(abs(now()->timestamp - $data['at']) > 120, 403);
        if (! MachinePolicies::for($machine)->discovery) {
            WebsiteReport::replace($machine, (int) $data['at'], []);

            return response()->noContent();
        }
        foreach ($data['routes'] as $route) {
            abort_if(WebsiteAddress::parse($route['url']) === null, 422);
        }
        WebsiteReport::replace($machine, (int) $data['at'], $data['routes']);

        // Warm public icons even when nobody has opened the directory yet.
        $jobs = [];
        foreach ((new ServiceWebsites($machine))->directory() as $row) {
            if (! isset($row['link']['iconUrl']) && ($job = RefreshWebsiteIcon::forLink($row['link'])) !== null) {
                $jobs[$job->uniqueId()] = $job;
            }
        }
        RefreshWebsiteIcon::refreshDue($jobs);

        // Return positions in this machine's own report, never URLs supplied by the panel.
        $checks = [];
        if ($request->header('X-Website-Checks') === '1' && $machine->workspace->isActive()) {
            $monitors = $this->monitors($machine)->pluck('id', 'url');
            foreach ($data['routes'] as $index => $route) {
                $address = WebsiteAddress::parse($route['url']);
                if ($address && isset($monitors[$address->url]) && ServiceWebsites::localCheck($address, $route)) {
                    $checks[$address->url] ??= $index.':'.$monitors[$address->url];
                }
            }
        }
        $headers = $checks ? ['X-Website-Checks' => implode(',', $checks)] : [];

        // Older collectors only understand 204. Offer this image's bundled file
        // to versioned clients, binding its signature to this specific report.
        $version = $request->header('X-Website-Collector');
        if (is_string($version) && preg_match('/^[a-f0-9]{64}$/D', $version)) {
            $collector = WebsiteReport::collector();
            if ($collector !== '' && hash('sha256', $collector) !== $version) {
                $signature = hash_hmac('sha256', "collector\n".hash('sha256', $body)."\n".$collector, WebsiteReport::signingKey($machine));

                return response($collector, 200, [
                    ...$headers,
                    'Content-Type' => 'application/octet-stream',
                    'X-Website-Release' => $signature,
                    'Cache-Control' => 'no-store',
                ]);
            }
        }

        return response()->noContent(204, $headers);
    }

    /** @return Builder<Monitor> */
    private function monitors(Machine $machine): Builder
    {
        return Monitor::query()->where('workspace_id', $machine->workspace_id)
            ->whereNull('probe_machine_uid')
            ->where('machine_id', $machine->id)->where('local_machine_uid', $machine->uid)
            ->where('type', 'http')->where('paused', false);
    }

    private function checks(Machine $machine, Request $request): Response
    {
        $data = Validator::make($request->json()->all(), [
            'at' => ['required', 'integer'],
            'routes' => ['missing'],
            'cross' => ['sometimes', 'boolean'],
            'checks' => ['required', 'array', 'list', 'max:256'],
            'checks.*' => ['array:id,url,status,ms'],
            'checks.*.id' => ['required', 'integer', 'distinct'],
            'checks.*.url' => ['required', 'string', 'max:1024'],
            'checks.*.status' => ['present', 'nullable', 'integer', 'between:100,599'],
            'checks.*.ms' => ['required', 'integer', 'between:0,90000'],
        ])->validate();
        abort_if(abs(now()->timestamp - $data['at']) > 120, 403);
        if (! MachinePolicies::for($machine)->discovery) {
            return response()->noContent();
        }
        if ($data['cross'] ?? false) {
            $tasks = (new TailscaleNetwork($machine->workspace))->tasks($machine);
            $monitors = Monitor::whereIn('id', array_keys($tasks))->get()->keyBy('id');
        } else {
            $monitors = $this->monitors($machine)->get()->keyBy('id');
            $directory = (new ServiceWebsites($machine))->directory();
        }
        $runner = app(MonitorRunner::class);
        foreach ($data['checks'] as $check) {
            $monitor = $monitors->get($check['id']);
            $address = WebsiteAddress::parse($check['url']);
            if (! $monitor || ! $address || $monitor->url !== $address->url
                || (isset($directory) && ! ($directory[$address->url]['link']['localCheck'] ?? false))) {
                continue;
            }
            $status = isset($check['status']) ? (int) $check['status'] : null;
            $ms = (int) $check['ms'];
            $ok = $monitor->expected_status !== null ? $status === $monitor->expected_status : $status >= 200 && $status < 400;
            $runner->applyLocal($monitor, $ok ? new ProbeResult(true, $ms, $status)
                : ProbeResult::fail($status === null ? 'No response.' : "Returned {$status}.", $ms, $status));
        }

        return response()->noContent();
    }
}
