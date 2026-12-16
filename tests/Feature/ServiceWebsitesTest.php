<?php

use App\Enums\Plan;
use App\Models\Machine;
use App\Models\Monitor;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Traffic\ExistingSites;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

function serviceWebsiteMachine(Workspace $workspace, string $name = 'edge', ?string $hostedBy = null): Machine
{
    $service = ['key' => 'docker:123abc', 'name' => 'portal', 'manager' => 'docker', 'kind' => 'app', 'status' => 'running', 'ports' => [18080], 'confidence' => 95, 'details' => []];
    $site = ['site' => 'nginx.portal.example.com', 'server' => 'nginx', 'names' => ['PORTAL.example.com', 'www.example.com', '*.example.com', '_', 'bad/name.example.com'], 'upstream_ports' => [18080]];
    $sites = [$site];
    foreach (['shared', 'catch_all', 'manual'] as $flag) {
        $sites[] = [...$site, 'site' => 'nginx.'.$flag, 'names' => [$flag.'.example.com'], $flag => true];
    }
    $sites[] = [...$site, 'site' => 'nginx.other.example.com', 'names' => ['other.example.com'], 'upstream_ports' => [8081]];

    return Machine::factory()->for($workspace)->create([
        'name' => $name, 'daemon_version' => '0.1.1-pre.58', 'hosted_by' => $hostedBy,
        'inventory' => ['scanned_at' => now()->timestamp, 'complete' => true, 'services' => [$service], 'listeners' => []],
        'traffic_sites' => ExistingSites::stored($sites),
        'service_labels' => ['container:portal' => 'Customer portal'],
        'service_links' => ['container:portal' => ['http://PORTAL.example.com:8080/admin#tab', 'http://portal.example.com:8080/admin#settings', 'https://portal.example.com/health']],
    ]);
}

test('website discovery merges aliases with manual links without persisting discovered names', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = serviceWebsiteMachine($workspace);
    $saved = $machine->service_links['container:portal'];
    $url = $workspace->url('/machines/'.$machine->id.'/services/docker:123abc');

    $this->actingAs($workspace->owner)->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('websiteLinks', $saved)
        ->has('websites', 3)
        ->where('websites.0.url', 'http://portal.example.com:8080/admin#tab')
        ->where('websites.0.source', 'manual')
        ->where('websites.1.url', 'https://portal.example.com/health')
        ->where('websites.2.url', 'https://www.example.com')
        ->where('websites.2.source', 'discovered')
        ->where('websites.2.canMonitor', true)
        ->where('websiteMonitorSettings.canCreate', true));
    expect($machine->fresh()->service_links['container:portal'])->toBe($saved);

    $this->putJson($url.'/links', ['urls' => []])->assertOk();
    $this->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('websiteLinks', [])->has('websites', 2)
        ->where('websites.0.url', 'https://portal.example.com')->where('websites.0.source', 'discovered'));
    expect($machine->fresh()->service_links)->toBeNull();
});

test('workspace members get website links and monitor summaries for their workspace in one lookup', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $first = serviceWebsiteMachine($workspace, 'a');
    $second = serviceWebsiteMachine($workspace, 'b');
    $foreign = Workspace::factory()->onPlan(Plan::Pro)->create();
    serviceWebsiteMachine($foreign, 'private');

    $addMonitor = fn (Workspace $owner, ?int $machine, string $url, bool $paused = false): Monitor => $owner->monitors()->create([
        'name' => 'Portal', 'machine_id' => $machine, 'type' => 'http', 'url' => $url,
        'interval_seconds' => 60, 'timeout_seconds' => 10, 'status' => 'up', 'last_response_ms' => 42, 'paused' => $paused,
    ]);
    $addMonitor($foreign, null, 'https://www.example.com');
    $fallback = $addMonitor($workspace, null, 'HTTPS://WWW.EXAMPLE.COM:443/');
    $local = $addMonitor($workspace, $second->id, 'https://www.example.com/#status', true);
    $manual = $addMonitor($workspace, $first->id, 'http://portal.example.com:8080/admin#overview');
    $addMonitor($workspace, $first->id, 'https://www.example.com/other');

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $lookups = 0;
    DB::listen(function (QueryExecuted $query) use (&$lookups) {
        if (str_contains($query->sql, 'last_response_ms') && str_contains($query->sql, 'monitors')) {
            $lookups++;
        }
    });
    $this->actingAs($viewer)->get($workspace->url('/websites'))->assertInertia(fn (Assert $page) => $page
        ->component('workspace/Websites')
        ->where('extensions.nav', fn ($nav) => collect($nav)->contains(fn ($item) => $item['path'] === '/websites' && $item['icon'] === 'globe'))
        ->has('websites', 6)->where('websiteMonitorSettings.canCreate', false)
        ->where('websites.0.machineId', $first->id)->where('websites.0.serviceName', 'Customer portal')
        ->where('websites.0.serviceHref', $workspace->url('/machines/'.$first->id.'/services/docker:123abc'))
        ->where('websites.0.url', 'http://portal.example.com:8080/admin#tab')->where('websites.0.monitor.id', $manual->id)
        ->where('websites.1.monitor', null)->where('websites.2.monitor.id', $fallback->id)
        ->where('websites.2.monitor.status', 'up')->where('websites.2.monitor.lastResponseMs', 42)
        ->where('websites.5.monitor.id', $local->id)->where('websites.5.monitor.machineId', $second->id)
        ->where('websites.5.monitor.href', $workspace->url('/monitors/'.$local->id))
        ->where('websites.5.monitor.paused', true)->where('websites.5.monitor.status', 'paused'));
    expect($lookups)->toBe(1);
    $this->get($foreign->url('/websites'))->assertForbidden();
});

test('the Chinese dashboard links to the website directory', function () {
    $workspace = Workspace::factory()->create();
    $workspace->owner->forceFill(['locale' => 'zh-CN', 'dashboard_design' => 'new'])->save();

    $this->actingAs($workspace->owner)->get($workspace->url('/websites'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/Websites')
            ->where('locale', 'zh-CN')
            ->where('extensions.nav', fn ($nav) => collect($nav)->contains(
                fn ($item) => $item['path'] === '/websites' && $item['label'] === '网站目录',
            )));
});

test('the website directory excludes package-hosted machines', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = serviceWebsiteMachine($workspace);
    serviceWebsiteMachine($workspace, 'agent', 'serveros-agents');

    $this->actingAs($workspace->owner)->get($workspace->url('/websites'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('websites', fn ($rows) => $rows->pluck('machineId')->unique()->all() === [$machine->id]));
});

test('machine and workspace service lists include only the primary website and its count', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = serviceWebsiteMachine($workspace);
    $primary = ['url' => 'http://portal.example.com:8080/admin#tab', 'count' => 3];

    $this->actingAs($workspace->owner)->get($workspace->url('/services'))
        ->assertInertia(fn (Assert $page) => $page->where('services.0.website', $primary));
    $this->get($workspace->url('/machines/'.$machine->id.'/services'))
        ->assertInertia(fn (Assert $page) => $page->where('machine.inventory.services.0.website', $primary));
});
