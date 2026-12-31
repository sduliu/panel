<?php

use App\Models\Machine;
use App\Models\Monitor;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\MonitorAlert;
use App\Support\Machines\MachinePolicies;
use App\Support\Monitors\MonitorRunner;
use App\Support\Monitors\MonitorSettings;
use App\Support\ServiceWebsites\WebsiteReport;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config(['serveros.edition' => 'self-hosted', 'monitors.check_certificates' => true]);
    Notification::fake();
    Http::fake();
    $this->space = Workspace::factory()->create(['alert_email' => true]);
    $this->node = Machine::factory()->for($this->space)->create([
        'uid' => (string) Str::uuid(), 'name' => 'edge',
        'inventory' => ['services' => [
            ['manager' => 'docker', 'key' => 'docker:abc', 'name' => 'sub2api'],
            ['manager' => 'docker', 'key' => 'docker:xyz', 'name' => 'subboost-app-1'],
        ]],
    ]);
    $this->privateUrl = 'https://node.tail123.ts.net:8445';
    $this->routes = [
        ['container' => 'sub2api', 'url' => $this->privateUrl.'/', 'via' => 'tailscale'],
        ['container' => 'sub2api', 'url' => 'https://a.example.org', 'via' => 'cloudflare'],
        ['container' => 'sub2api', 'url' => 'https://b.example.org', 'via' => 'cloudflare'],
        ['container' => 'sub2api', 'url' => 'https://c.example.org', 'via' => 'cloudflare'],
        ['container' => 'subboost-app-1', 'url' => 'http://100.70.0.1:1234', 'via' => 'docker'],
    ];
    $this->report = function (Machine $machine, array $payload) {
        $body = ['at' => now()->timestamp, ...$payload];

        return $this->postJson('/api/website-reports/'.$machine->uid, $body, [
            'X-Website-Signature' => hash_hmac('sha256', json_encode($body, JSON_THROW_ON_ERROR), WebsiteReport::signingKey($machine)),
            'X-Website-Checks' => '1',
        ]);
    };
    ($this->report)($this->node, ['routes' => $this->routes])->assertNoContent()->assertHeaderMissing('X-Website-Checks');
    $this->endpoint = $this->space->url('/monitors');
    $this->payload = [
        'type' => 'http', 'name' => 'Sub2API', 'local' => true, 'machine_id' => $this->node->id,
        'url' => $this->privateUrl, 'alerts' => true, 'interval' => 300, 'timeout' => 5,
    ];
});

test('Tailscale reports merge devices and restrict cross-node checks to the selected peer and discovered address', function () {
    $source = Machine::factory()->for($this->space)->create(['uid' => (string) Str::uuid(), 'name' => 'probe']);
    $target = [
        'id' => 'node1', 'name' => 'edge', 'dns' => 'node.tail123.ts.net', 'ips' => ['100.70.0.1'],
        'owner' => 'user@example.org', 'os' => 'linux', 'online' => true, 'lastSeen' => null, 'subnets' => [], 'version' => '1.2.3',
    ];
    $probe = [...$target, 'id' => 'node2', 'name' => 'probe', 'dns' => 'probe.tail123.ts.net', 'ips' => ['100.70.0.2']];
    $other = [...$target, 'id' => 'node3', 'name' => 'phone', 'dns' => null, 'ips' => ['100.70.0.3'], 'online' => false, 'version' => null];
    $nodes = ['nodes' => [$probe, $target, $other]];
    ($this->report)($this->node, ['nodes' => [$target, $probe]])->assertNoContent();
    $page = $this->space->url('/tailscale');
    $viewer = User::factory()->create();
    $this->space->members()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer)->get($page)->assertForbidden();
    $this->actingAs($this->space->owner);
    $payload = [...$this->payload, 'probe_id' => $source->id];
    $this->postJson($this->endpoint, $payload)->assertUnprocessable();
    ($this->report)($source, $nodes)->assertNoContent();
    $this->get($page)->assertInertia(fn (Assert $view) => $view->component('workspace/Tailscale')
        ->has('devices', 3)->has('sources', 2)->has('targets', 2)
        ->where('targets.0.probes.0.id', $source->id)->where('targets.0.probes.0.monitor', null));
    foreach ([
        ['probe_id' => $this->node->id], ['probe_id' => Machine::factory()->create()->id],
        ['url' => $this->privateUrl.'/private'], ['local' => false],
    ] as $change) {
        $this->postJson($this->endpoint, [...$payload, ...$change])->assertUnprocessable();
    }
    $this->postJson($this->endpoint, $this->payload)->assertCreated();
    $this->postJson($this->endpoint, $payload)->assertCreated();
    $this->postJson($this->endpoint, $payload)->assertOk();
    expect(Monitor::count())->toBe(2);
    $monitor = Monitor::whereNotNull('probe_machine_uid')->sole();
    $this->putJson($this->endpoint.'/'.$monitor->id, [...$this->payload, 'name' => 'Peer'])->assertRedirect();
    expect($monitor->fresh()->probe_machine_uid)->toBe($source->uid);
    $response = ($this->report)($source, $nodes)->assertOk()->assertHeader('X-Website-Probes');
    $response->assertExactJson([['id' => $monitor->id, 'peer' => 'node1', 'url' => $this->privateUrl]]);
    $check = ['id' => $monitor->id, 'url' => $this->privateUrl, 'status' => 200, 'ms' => 38];
    $result = ['cross' => true, 'checks' => [$check]];
    ($this->report)($this->node, $result)->assertNoContent();
    ($this->report)($source, ['checks' => [$check]])->assertNoContent();
    ($this->report)($source, ['cross' => true, 'checks' => [[...$check, 'url' => $this->routes[4]['url']]]])->assertNoContent();
    expect($monitor->checks()->count())->toBe(0);
    ($this->report)($source, $result)->assertNoContent();
    ($this->report)($source, $result)->assertNoContent();
    expect($monitor->checks()->sole()->response_ms)->toBe(38)
        ->and(Monitor::whereNull('probe_machine_uid')->sole()->status)->toBe('pending');
    $this->get($page)->assertInertia(fn (Assert $view) => $view->where('targets.0.probes.0.monitor.status', 'up')
        ->where('targets.0.probes.0.code', 200));
    $this->travel(5)->minutes();
    ($this->report)($source, ['nodes' => [$probe, $other]])->assertNoContent();
    ($this->report)($source, $result)->assertNoContent();
    expect($monitor->checks()->count())->toBe(1);
    $this->travel(16)->minutes();
    $this->get($page)->assertInertia(fn (Assert $view) => $view->has('devices', 0)->has('targets', 0));
    Http::assertNothingSent();
});

test('one app combines its public and private addresses and keeps private monitor ownership machine-specific', function () {
    $other = Machine::factory()->for($this->space)->create([
        'uid' => (string) Str::uuid(), 'name' => 'second', 'inventory' => $this->node->inventory,
    ]);
    ($this->report)($other, ['routes' => [$this->routes[0]]])->assertNoContent();
    $this->actingAs($this->space->owner)->postJson($this->endpoint, $this->payload)->assertCreated();
    $this->postJson($this->endpoint, $this->payload)->assertOk();
    $monitor = Monitor::sole();
    expect($monitor->local_machine_uid)->toBe($this->node->uid);
    $this->get($this->space->url('/websites'))->assertInertia(fn (Assert $page) => $page
        ->has('websites', 6)
        ->where('websites.0.name', 'Sub2API')->where('websites.0.localCheck', true)
        ->where('websites.0.monitor.id', $monitor->id)->where('websites.5.monitor', null)
        ->where('websites.4.name', 'SubBoost')->where('websites.4.localCheck', true)
        ->where('websites', fn ($rows) => $rows->take(4)->pluck('domainGroup')->unique()->count() === 1
            && $rows->pluck('domainGroup')->unique()->count() === 3));
    $this->postJson($this->endpoint, [...$this->payload, 'machine_id' => $other->id])->assertCreated();
    $this->postJson($this->endpoint, [...$this->payload, 'url' => $this->routes[4]['url']])->assertCreated();
    expect(Monitor::count())->toBe(3);
    Http::assertNothingSent();
});

test('local monitors only accept the selected machine’s discovered private endpoints', function () {
    $viewer = User::factory()->create();
    $this->space->members()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer)->postJson($this->endpoint, $this->payload)->assertForbidden();
    $this->actingAs($this->space->owner);
    foreach ([
        ['machine_id' => Machine::factory()->create()->id], ['url' => 'http://127.0.0.1'],
        ['url' => $this->privateUrl.'/admin'], ['url' => $this->routes[1]['url']],
        ['interval' => 60], ['keyword' => 'test'], ['timeout' => 10],
    ] as $change) {
        $this->postJson($this->endpoint, [...$this->payload, ...$change])->assertUnprocessable();
    }
    MachinePolicies::for($this->node)->update(['discovery' => false]);
    $this->postJson($this->endpoint, $this->payload)->assertUnprocessable();
    expect(Monitor::count())->toBe(0);
});

test('signed local checks record HTTP results once, confirm an outage and alert on recovery', function () {
    $this->actingAs($this->space->owner)->postJson($this->endpoint, $this->payload)->assertCreated();
    $monitor = Monitor::sole();
    $this->putJson($this->endpoint.'/'.$monitor->id, [...$this->payload, 'url' => 'https://other.test'])->assertUnprocessable();
    $this->putJson($this->endpoint.'/'.$monitor->id, [...$this->payload, 'name' => 'Portal'])->assertRedirect();
    $this->postJson($this->endpoint.'/'.$monitor->id.'/check')->assertUnprocessable();
    ($this->report)($this->node, ['routes' => [...$this->routes, $this->routes[0]]])->assertHeader('X-Website-Checks', '0:'.$monitor->id);
    $check = ['id' => $monitor->id, 'url' => $this->privateUrl.'/', 'status' => 503, 'ms' => 36];
    $send = fn ($status) => ($this->report)($this->node, ['checks' => [[...$check, 'status' => $status]]])->assertNoContent();
    $other = Machine::factory()->for($this->space)->create(['uid' => (string) Str::uuid()]);
    ($this->report)($other, ['checks' => [$check]])->assertNoContent();
    ($this->report)($this->node, ['checks' => [[...$check, 'url' => $this->routes[4]['url']]]])->assertNoContent();
    ($this->report)($this->node, ['checks' => [$check], 'at' => now()->timestamp - 121])->assertForbidden();
    expect($monitor->checks()->count())->toBe(0);
    $send(503);
    $send(503);
    expect($monitor->checks()->sole()->status_code)->toBe(503)->and($monitor->fresh()->failures)->toBe(1);
    Notification::assertNothingSent();
    $this->travel(5)->minutes();
    $send(null);
    expect($monitor->fresh()->status)->toBe('down')->and($monitor->openIncident()->exists())->toBeTrue();
    Notification::assertSentTo($this->space->owner, MonitorAlert::class, fn ($alert) => $alert->subject === 'Portal is down');
    $this->travel(5)->minutes();
    $send(302);
    expect($monitor->fresh()->status)->toBe('up')->and($monitor->fresh()->last_response_ms)->toBe(36)
        ->and($monitor->openIncident()->exists())->toBeFalse();
    Notification::assertSentTo($this->space->owner, MonitorAlert::class, fn ($alert) => $alert->subject === 'Portal is back up');
    MonitorSettings::pause($monitor->fresh(), true);
    $this->travel(5)->minutes();
    ($this->report)($this->node, ['routes' => $this->routes])->assertHeaderMissing('X-Website-Checks');
    $send(500);
    expect($monitor->checks()->count())->toBe(3);
    Http::assertNothingSent();
});

test('missing local reports cannot leave stale uptime or trigger a panel probe', function () {
    $this->actingAs($this->space->owner)->postJson($this->endpoint, $this->payload)->assertCreated();
    $monitor = Monitor::sole();
    $runner = app(MonitorRunner::class);
    $this->travel(1)->seconds();
    ($this->report)($this->node, ['routes' => []])->assertNoContent();
    ($this->report)($this->node, ['checks' => [[
        'id' => $monitor->id, 'url' => $this->privateUrl, 'status' => 200, 'ms' => 12,
    ]]])->assertNoContent();
    $runner->run(collect([$monitor]));
    expect($monitor->checks()->count())->toBe(0);
    foreach ([1, 2] as $attempt) {
        $this->travel(8)->minutes();
        $runner->runDue();
        $runner->runDue();
        expect($monitor->fresh()->failures)->toBe($attempt);
    }
    expect($monitor->fresh()->status)->toBe('down');
    ($this->report)($this->node, ['routes' => $this->routes])->assertHeader('X-Website-Checks', '0:'.$monitor->id);
    ($this->report)($this->node, ['checks' => [[
        'id' => $monitor->id, 'url' => $this->privateUrl, 'status' => 200, 'ms' => 12,
    ]]])->assertNoContent();
    expect($monitor->fresh()->status)->toBe('up');
    Http::assertNothingSent();
});

test('unmanaged Tailscale peers can be monitored through a managed probe machine without weakening SSRF checks', function () {
    $source = Machine::factory()->for($this->space)->create(['uid' => (string) Str::uuid(), 'name' => 'gcp-tokyo']);
    $probe = [
        'id' => 'node-probe', 'name' => 'gcp-tokyo', 'dns' => 'gcp.tail123.ts.net', 'ips' => ['100.70.0.2'],
        'owner' => 'user@example.org', 'os' => 'linux', 'online' => true, 'lastSeen' => null, 'subnets' => [], 'version' => '1.80.0',
    ];
    $haos = [
        ...$probe, 'id' => 'node-haos', 'name' => 'homeassistant', 'dns' => 'homeassistant.tail123.ts.net', 'ips' => ['100.70.0.5'],
    ];
    $spoofed = [
        ...$probe, 'id' => 'node-meta', 'name' => 'meta', 'dns' => 'meta.tail123.ts.net', 'ips' => ['169.254.169.254'],
    ];
    $nodes = ['nodes' => [$probe, $haos, $spoofed]];
    ($this->report)($source, $nodes)->assertNoContent();

    $viewer = User::factory()->create();
    $this->space->members()->attach($viewer, ['role' => 'viewer']);
    $payload = [
        'type' => 'http', 'name' => 'Home Assistant', 'local' => true, 'machine_id' => null,
        'probe_id' => $source->id, 'url' => 'https://homeassistant.tail123.ts.net/',
        'alerts' => true, 'interval' => 300, 'timeout' => 5,
    ];
    $this->actingAs($viewer)->postJson($this->endpoint, $payload)->assertForbidden();
    $this->actingAs($this->space->owner);

    $otherSpaceProbe = Machine::factory()->create(['uid' => (string) Str::uuid()]);
    foreach ([
        ['probe_id' => null],
        ['probe_id' => $this->node->id],
        ['probe_id' => $otherSpaceProbe->id],
        ['local' => false],
        ['interval' => 60],
        ['timeout' => 10],
        ['keyword' => 'home'],
        ['url' => 'http://127.0.0.1'],
        ['url' => 'http://169.254.169.254/latest/meta-data'],
        ['url' => 'http://192.168.1.10:8123'],
        ['url' => 'http://10.0.0.5'],
        ['url' => 'http://homeassistant.tail123.ts.net'],
        ['url' => 'https://homeassistant.tail123.ts.net/?token=abc'],
        ['url' => 'https://homeassistant.tail123.ts.net/#status'],
        ['url' => 'https://unknown.tail123.ts.net'],
        ['url' => 'https://gcp.tail123.ts.net'],
        ['url' => 'https://meta.tail123.ts.net'],
        ['url' => 'http://169.254.169.254'],
        ['url' => 'https://public.example.com'],
    ] as $change) {
        $this->postJson($this->endpoint, [...$payload, ...$change])->assertUnprocessable();
    }

    $this->postJson($this->endpoint, $payload)->assertCreated();
    $this->postJson($this->endpoint, $payload)->assertOk();
    $monitor = Monitor::whereNull('machine_id')->whereNull('local_machine_uid')->sole();
    expect($monitor->probe_machine_uid)->toBe($source->uid)
        ->and($monitor->url)->toBe('https://homeassistant.tail123.ts.net')
        ->and($monitor->isLocal())->toBeTrue()
        ->and($monitor->next_check_at->gt(now()->addMinutes(5)))->toBeTrue();

    // Runner must never probe unmanaged Tailscale monitors from the panel.
    app(MonitorRunner::class)->run(collect([$monitor]));
    expect($monitor->checks()->count())->toBe(0);
    $this->postJson($this->endpoint.'/'.$monitor->id.'/check')->assertUnprocessable();

    $this->putJson($this->endpoint.'/'.$monitor->id, [...$payload, 'url' => 'https://other.tail123.ts.net'])->assertUnprocessable()->assertJsonValidationErrors('url');
    $this->putJson($this->endpoint.'/'.$monitor->id, [...$payload, 'machine_id' => $this->node->id])->assertUnprocessable()->assertJsonValidationErrors('url');
    $this->putJson($this->endpoint.'/'.$monitor->id, [...$payload, 'probe_id' => $this->node->id])->assertUnprocessable()->assertJsonValidationErrors('probe_id');
    $this->putJson($this->endpoint.'/'.$monitor->id, [...$payload, 'name' => 'HAOS'])->assertRedirect();
    expect($monitor->fresh()->name)->toBe('HAOS')->and($monitor->fresh()->probe_machine_uid)->toBe($source->uid);
    $withoutProbe = collect($payload)->except('probe_id')->all();
    $this->putJson($this->endpoint.'/'.$monitor->id, [...$withoutProbe, 'name' => 'HAOS Home', 'alerts' => false, 'expected_status' => 200])->assertRedirect();
    expect($monitor->fresh())
        ->name->toBe('HAOS Home')
        ->alerts->toBeFalse()
        ->expected_status->toBe(200)
        ->machine_id->toBeNull()
        ->local_machine_uid->toBeNull()
        ->probe_machine_uid->toBe($source->uid);

    // Tailscale IP URL for the same peer is also accepted.
    $this->postJson($this->endpoint, [...$payload, 'name' => 'HAOS IP', 'url' => 'http://100.70.0.5:8123'])->assertCreated();

    $response = ($this->report)($source, $nodes)->assertOk()->assertHeader('X-Website-Probes');
    $tasks = collect($response->json())->keyBy('id');
    expect($tasks->get($monitor->id))->toBe([
        'id' => $monitor->id,
        'url' => 'https://homeassistant.tail123.ts.net',
        'peer' => 'node-haos',
    ]);

    $check = ['id' => $monitor->id, 'url' => 'https://homeassistant.tail123.ts.net', 'status' => 200, 'ms' => 42];
    ($this->report)($this->node, ['cross' => true, 'checks' => [$check]])->assertNoContent();
    ($this->report)($source, ['checks' => [$check]])->assertNoContent();
    expect($monitor->checks()->count())->toBe(0);

    ($this->report)($source, ['cross' => true, 'checks' => [$check]])->assertNoContent();
    expect($monitor->fresh()->status)->toBe('up')
        ->and($monitor->fresh()->last_response_ms)->toBe(42)
        ->and($monitor->checks()->sole()->status_code)->toBe(200);

    $this->get($this->space->url('/tailscale'))->assertInertia(fn (Assert $view) => $view
        ->component('workspace/Tailscale')
        ->where('targets', fn ($targets) => $targets->contains(fn ($target) => $target['url'] === 'https://homeassistant.tail123.ts.net'
            && $target['machineId'] === null
            && $target['machineName'] === 'homeassistant'
            && $target['probes'][0]['id'] === $source->id
            && $target['probes'][0]['monitor']['status'] === 'up'
            && $target['probes'][0]['code'] === 200)));

    // Dropping the peer from the probe's Tailscale snapshot stops dispatching and accepting results.
    $this->travel(5)->minutes();
    ($this->report)($source, ['nodes' => [$probe]])->assertNoContent();
    ($this->report)($source, ['cross' => true, 'checks' => [$check]])->assertNoContent();
    expect($monitor->checks()->count())->toBe(1);

    Http::assertNothingSent();
});
