<?php

use App\Enums\Plan;
use App\Models\Machine;
use App\Models\Monitor;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Machines\MachinePolicies;
use App\Support\ServiceWebsites\ServiceWebsites;
use App\Support\ServiceWebsites\WebsiteReport;
use App\Support\Traffic\ExistingSites;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

test('signed machine routes link to their containers, expire and respect manual links', function () {
    config(['serveros.edition' => 'self-hosted']);
    $workspace = Workspace::factory()->create();
    $machine = serviceWebsiteMachine($workspace);
    $service = $machine->inventory['services'][0];
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'inventory' => ['services' => [
            $service,
            [...$service, 'name' => 'api', 'key' => 'docker:456def', 'details' => ['image' => 'vendor/cli-proxy-api:latest']],
        ]],
        'traffic_sites' => null,
        'service_links' => ['container:portal' => ['https://manual.example.com']],
    ])->save();

    $url = '/api/website-reports/'.$machine->uid;
    $routes = [
        ['container' => 'portal', 'url' => 'https://node.tail123.ts.net:8443/', 'via' => 'tailscale'],
        ['container' => 'portal', 'url' => 'https://portal.example.com', 'via' => 'cloudflare'],
        ['container' => 'portal', 'url' => 'https://www.example.com', 'via' => 'cloudflare'],
        ['container' => 'portal', 'url' => 'https://manual.example.com/', 'via' => 'cloudflare'],
        ['container' => 'api', 'url' => 'http://100.70.0.1:8317', 'via' => 'docker'],
        ['container' => 'gone', 'url' => 'http://100.70.0.1:9090', 'via' => 'docker'],
    ];
    $send = function (array $routes, int $at) use ($url, $machine) {
        $body = compact('at', 'routes');

        return $this->postJson($url, $body, [
            'X-Website-Signature' => hash_hmac('sha256', json_encode($body, JSON_THROW_ON_ERROR), WebsiteReport::signingKey($machine)),
        ]);
    };
    $now = now()->timestamp;
    $this->postJson($url, [])->assertForbidden();
    $send($routes, $now - 121)->assertForbidden();
    $send([[...$routes[0], 'url' => 'javascript:void(0)']], $now)->assertUnprocessable();
    $send($routes, $now)->assertNoContent();
    $send([], $now - 1)->assertNoContent();
    $this->actingAs($workspace->owner)->get($workspace->url('/websites'))->assertInertia(fn (Assert $page) => $page
        ->has('websites', 5)
        ->where('websites.0.source', 'manual')
        ->where('websites.1.url', 'https://node.tail123.ts.net:8443')
        ->where('websites.1.name', 'Customer portal')
        ->where('websites.1.canMonitor', false)
        ->where('websites.2.via', 'cloudflare')
        ->where('websites.2.canMonitor', true)
        ->where('websites.4.name', 'CLIProxyAPI')
        ->where('websites.4.isApi', true)
        ->where('websites.4.canMonitor', false)
        ->where('websites', fn ($rows) => $rows[2]['domainGroup'] === $rows[3]['domainGroup']));
    $send([], $now + 1)->assertNoContent();
    expect(WebsiteReport::byContainer($machine))->toBeEmpty();
    $send($routes, $now + 2)->assertNoContent();
    $this->travel(21)->minutes();
    expect(WebsiteReport::byContainer($machine))->toBeEmpty();
});

test('website reports identify local handlers, retain titles, and sign only a changed collector', function () {
    config(['serveros.edition' => 'self-hosted']);
    $machine = Machine::factory()->create([
        'uid' => (string) Str::uuid(),
        'inventory' => ['services' => [
            ['key' => 'systemd:nginx-ui.service', 'name' => 'nginx-ui', 'manager' => 'systemd', 'ports' => [19090]],
        ]],
    ]);
    $key = WebsiteReport::signingKey($machine);
    $send = function (array $routes, string $version) use ($machine, $key) {
        $body = ['at' => now()->timestamp, 'routes' => $routes];
        $raw = json_encode($body, JSON_THROW_ON_ERROR);
        $response = $this->postJson('/api/website-reports/'.$machine->uid, $body, [
            'X-Website-Signature' => hash_hmac('sha256', $raw, $key),
            'X-Website-Collector' => $version,
        ]);
        if ($response->status() === 200) {
            $release = "collector\n".hash('sha256', $raw)."\n".WebsiteReport::collector();
            $response->assertContent(WebsiteReport::collector())->assertHeader('X-Website-Release', hash_hmac('sha256', $release, $key));
        }

        return $response;
    };
    $current = hash('sha256', WebsiteReport::collector());
    $ui = ['port' => 19090, 'via' => 'tailscale', 'url' => 'https://node.tail123.ts.net:8443'];
    $studio = ['port' => 4567, 'via' => 'tailscale', 'url' => 'https://node.tail123.ts.net/studio'];
    $send([[...$ui, 'container' => 'other']], $current)->assertUnprocessable();
    $send([[...$ui, 'port' => 0]], $current)->assertUnprocessable();
    $send([$ui, [...$studio, 'title' => 'Studio']], str_repeat('0', 64))->assertOk();
    $this->travel(5)->minutes();
    $path = [...$ui, 'url' => 'https://node.tail123.ts.net/paseo'];
    $send([$ui, $studio, $path], $current)->assertNoContent();
    $rows = (new ServiceWebsites($machine))->directory();
    expect($rows)->toHaveCount(3)
        ->and($rows[$path['url']]['name'])->toBe('paseo')
        ->and($rows[$ui['url']]['service']['name'])->toBe('nginx-ui')
        ->and($rows[$studio['url']]['service'])->toBeNull()
        ->and($rows[$studio['url']]['name'])->toBe('Studio')
        ->and($rows[$studio['url']]['link']['canMonitor'])->toBeFalse();
    MachinePolicies::for($machine)->update(['discovery' => false]);
    $this->travel(5)->minutes();
    $send([$ui], $current)->assertNoContent();
    expect(WebsiteReport::byContainer($machine))->toBeEmpty();
    $machine->forceFill(['disconnected_at' => now()])->save();
    $send([$ui], $current)->assertForbidden();
});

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

test('a website belongs to its upstream ahead of the proxy, its admin UI and Docker', function () {
    $workspace = Workspace::factory()->create();
    $machine = serviceWebsiteMachine($workspace);
    $system = fn (string $name) => ['key' => "systemd:{$name}.service", 'name' => $name, 'manager' => 'systemd', 'ports' => [18080]];
    $portal = $machine->inventory['services'][0];
    $services = [$system('docker'), $system('nginx-ui'), $system('nginx'), $portal];
    $machine->forceFill([
        'inventory' => ['services' => $services],
        'service_links' => null,
        'traffic_sites' => ExistingSites::stored([
            ['site' => 'nginx.portal', 'server' => 'nginx', 'names' => ['portal.example.com'], 'upstream_ports' => [18080]],
            ['site' => 'nginx.static', 'server' => 'nginx', 'names' => ['static.example.com'], 'configs' => ['/etc/nginx/docs.conf']],
            ['site' => 'nginx.aliases', 'server' => 'nginx', 'names' => ['a.example.com', 'b.example.com']],
            ['site' => 'nginx-portal.any', 'server' => 'nginx', 'names' => ['_'], 'container' => 'portal', 'catch_all' => true],
        ]),
    ])->save();
    $this->actingAs($workspace->owner)->get($workspace->url('/websites'))->assertInertia(fn (Assert $page) => $page
        ->has('websites', 4)
        ->where('websites.0.name', 'Customer portal')
        ->where('websites.0.serviceHref', $workspace->url('/machines/'.$machine->id.'/services/docker:123abc'))
        ->where('websites.1.name', 'docs')
        ->where('websites.1.domainGroup', null)
        ->where('websites.2.domainGroup', null)
        ->where('websites.3.domainGroup', null)
        ->where('websites.2.name', 'a')->where('websites.3.name', 'b'));
});

test('only aliases of the same backend endpoint share a directory group and service icon', function () {
    $workspace = Workspace::factory()->create();
    $first = serviceWebsiteMachine($workspace, 'alpha');
    $second = serviceWebsiteMachine($workspace, 'beta');
    foreach ([$first, $second] as $machine) {
        $machine->forceFill([
            'service_icons' => ['container:portal' => 'icons/portal.png'],
            'service_links' => ['container:portal' => [
                'https://a.example.com', 'https://b.example.com', 'https://c.example.com',
                'https://a.example.com/admin', 'https://a.example.com:8443', 'http://a.example.com', 'https://a.example.com?health',
            ]],
            'traffic_sites' => null,
        ])->save();
    }
    $this->actingAs($workspace->owner)->get($workspace->url('/websites'))->assertInertia(fn (Assert $page) => $page
        ->has('websites', 14)
        ->where('websites.0.iconUrl', fn ($url) => str_ends_with($url, '/icons/portal.png'))
        ->where('websites', function ($rows) {
            $groups = $rows->pluck('domainGroup');

            return $groups->filter()->count() === 14 && $groups->unique()->count() === 10
                && $groups->take(3)->unique()->count() === 1 && $groups[0] !== $groups[7];
        }));
});

test('website aliases are rendered in a floating list outside the directory table', function () {
    $page = file_get_contents(resource_path('js/pages/workspace/Websites.vue'));
    $domains = file_get_contents(resource_path('js/components/websites/WebsiteDomains.vue'));

    expect($page)->toContain('<WebsiteDomains', ':websites="group"')
        ->not->toContain('expanded ? group');
    expect($domains)->toContain('<PopoverPortal>', '<PopoverContent', 'v-for="item in websites"', '<WebsiteMonitorAction')
        ->not->toContain('<DashTr');
});

test('directory entries are scoped to a machine and can be renamed, annotated and removed independently', function () {
    $workspace = Workspace::factory()->create();
    $first = Machine::factory()->for($workspace)->create(['name' => 'empty']);
    $second = serviceWebsiteMachine($workspace, 'second');
    $url = $workspace->url('/websites');
    $data = ['action' => 'add', 'machineId' => $first->id, 'url' => 'https://WWW.example.com:443/', 'name' => 'Main', 'note' => 'Internal team'];
    $this->actingAs($workspace->owner)->putJson($url, $data)->assertOk();
    $this->putJson($url, [...$data, 'url' => 'https://www.example.com#top'])->assertJsonValidationErrors('url');
    $this->putJson($url, [...$data, 'action' => 'edit', 'machineId' => $second->id, 'name' => 'Portal'])->assertOk();
    $this->get($url)->assertInertia(fn (Assert $page) => $page->has('machines', 2)->has('websites', 4)
        ->where('websites.0.name', 'Main')->where('websites.0.standalone', true)
        ->where('websites.0.domainGroup', null)->where('websites.0.iconUrl', null)
        ->where('websites.0.note', 'Internal team')->where('websites.0.serviceHref', null)
        ->where('websites.3.name', 'Portal')->where('websites.3.source', 'discovered'));
    $this->putJson($url, [...$data, 'action' => 'remove', 'machineId' => $second->id])->assertUnprocessable();
    $this->putJson($url, [...$data, 'action' => 'edit', 'machineId' => $second->id, 'name' => '', 'note' => ''])->assertOk();
    $this->putJson($url, [...$data, 'action' => 'remove'])->assertOk();
    $this->get($url)->assertInertia(fn (Assert $page) => $page->has('machines', 2)->has('websites', 3)
        ->where('websites.2.name', 'Customer portal'));
    expect($second->fresh()->service_links)->toEqual($second->service_links);
});

test('directory changes require machine management and a valid address on a counted machine', function () {
    $workspace = Workspace::factory()->create();
    $machine = serviceWebsiteMachine($workspace);
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $url = $workspace->url('/websites');
    $data = ['action' => 'add', 'machineId' => $machine->id, 'url' => 'http://192.168.1.10:8080'];
    $this->actingAs($viewer)->putJson($url, $data)->assertForbidden();
    $this->actingAs($workspace->owner);
    foreach (['javascript:alert(1)', 'https://name:pass@example.org', 'file:///home/user'] as $invalid) {
        $this->putJson($url, [...$data, 'url' => $invalid])->assertJsonValidationErrors('url');
    }
    foreach ([Machine::factory()->create(), serviceWebsiteMachine($workspace, 'agent', 'serveros-agents')] as $other) {
        $this->putJson($url, [...$data, 'machineId' => $other->id])->assertNotFound();
    }
    $this->putJson($url, $data)->assertOk();
    $this->get($url)->assertInertia(fn (Assert $page) => $page->has('machines', 1)->where('websites.3.canMonitor', false));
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
