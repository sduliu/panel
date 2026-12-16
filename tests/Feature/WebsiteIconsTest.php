<?php

use App\Jobs\RefreshWebsiteIcon;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Monitors\HostResolver;
use App\Support\ServiceWebsites\WebsiteIconFetcher;
use App\Support\ServiceWebsites\WebsiteIconImage;
use App\Support\ServiceWebsites\WebsiteReport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->svg = '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h4v4z"/></svg>';
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            return $host === 'private.example.com' ? ['10.10.0.2'] : ['93.184.215.14'];
        }
    });
});

test('signed local icons survive a failed refresh and the panel uses its own favicon', function () {
    config(['serveros.edition' => 'self-hosted', 'queue.default' => 'database', 'app.url' => 'https://serveros.test']);
    Queue::fake();
    Http::fake();
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create([
        'uid' => (string) Str::uuid(),
        'inventory' => ['services' => [['name' => 'web', 'key' => 'docker:123abc', 'manager' => 'compose']]],
    ]);
    $report = function (array $routes) use ($machine) {
        $body = ['at' => now()->timestamp, 'routes' => $routes];

        $this->postJson('/api/website-reports/'.$machine->uid, $body, [
            'X-Website-Signature' => hash_hmac('sha256', json_encode($body, JSON_THROW_ON_ERROR), WebsiteReport::signingKey($machine)),
        ])->assertNoContent();
    };
    $local = ['container' => 'web', 'url' => 'https://node.tail123.ts.net:8443/', 'via' => 'tailscale'];
    $api = ['container' => 'web', 'url' => 'http://100.70.0.1:8317', 'via' => 'docker'];
    $panel = ['container' => 'web', 'url' => 'https://serveros.test', 'via' => 'cloudflare'];
    $icon = WebsiteIconImage::encode($this->svg);
    $report([
        [...$local, 'icon' => base64_encode($this->svg.str_repeat(' ', 60000))],
        [...$api, 'icon' => base64_encode('<svg onload="go()"/>')],
        $panel,
    ]);
    $url = $workspace->url('/websites');
    $this->actingAs($workspace->owner)->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('websites.0.iconUrl', null)
        ->where('websites.1.iconUrl', null)
        ->where('websites.2.iconUrl', WebsiteIconImage::encode(file_get_contents(public_path('favicon.ico')))));

    $this->travel(5)->minutes();
    $report([[...$local, 'icon' => base64_encode($this->svg)], [...$api, 'icon' => base64_encode($this->svg)]]);
    $this->travel(5)->minutes();
    $report([$local, [...$api, 'icon' => 'invalid'], [...$api, 'url' => 'http://100.70.0.1:8318']]);
    $this->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('websites.0.iconUrl', $icon)->where('websites.0.canMonitor', false)
        ->where('websites.1.iconUrl', $icon)->where('websites.1.iconPending', false)
        ->where('websites.2.iconUrl', null));
    Queue::assertNotPushed(RefreshWebsiteIcon::class);
    Http::assertNothingSent();
});

test('a report queues public icons before the first visit and supplies a fallback for the same container', function () {
    config(['serveros.edition' => 'self-hosted', 'queue.default' => 'database']);
    Queue::fake();
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create([
        'uid' => (string) Str::uuid(),
        'inventory' => ['services' => [['name' => 'web', 'key' => 'docker:123abc', 'manager' => 'compose']]],
    ]);
    $origin = 'https://public.example.org';
    $body = ['at' => now()->timestamp, 'routes' => [
        ['container' => 'web', 'url' => 'https://node.tail123.ts.net:8443', 'via' => 'tailscale'],
        ['container' => 'web', 'url' => $origin, 'via' => 'cloudflare'],
    ]];
    $this->postJson('/api/website-reports/'.$machine->uid, $body, [
        'X-Website-Signature' => hash_hmac('sha256', json_encode($body, JSON_THROW_ON_ERROR), WebsiteReport::signingKey($machine)),
    ])->assertNoContent();
    Queue::assertPushed(RefreshWebsiteIcon::class, 1);
    Queue::assertPushed(RefreshWebsiteIcon::class, fn ($job) => $job->origin === $origin);
    $icon = WebsiteIconImage::encode($this->svg);
    Cache::put((new RefreshWebsiteIcon($origin))->uniqueId(), ['url' => $icon, 'refresh' => now()->addDay()->timestamp]);
    $this->actingAs($workspace->owner)->get($workspace->url('/websites'))->assertInertia(fn (Assert $page) => $page
        ->where('websites.0.iconUrl', $icon)->where('websites.1.iconUrl', $icon));
    Cache::forget((new RefreshWebsiteIcon($origin))->uniqueId());
    $routes = $body['routes'];
    $routes[0]['icon'] = base64_encode($this->svg);
    WebsiteReport::replace($machine, now()->addMinutes(5)->timestamp, $routes);
    $this->get($workspace->url('/websites'))->assertInertia(fn (Assert $page) => $page
        ->where('websites.0.iconUrl', $icon)->where('websites.1.iconUrl', $icon)
        ->where('websites.1.iconPending', false));
});

test('animated favicons keep only validated static artwork', function () {
    $animated = str_replace('</svg>', '<animate attributeName="x"/><animateTransform/><animate/></svg>', $this->svg);
    expect(WebsiteIconImage::encode($animated))->toBe(WebsiteIconImage::encode($this->svg))
        ->and(WebsiteIconImage::encode(str_replace('</svg>', '<script/></svg>', $animated)))->toBeNull();
});

test('the directory queues one refresh per origin and delivers cached icons in the page', function () {
    config(['queue.default' => 'database']);
    Queue::fake();
    Http::fake();
    $workspace = Workspace::factory()->create();
    $urls = ['https://app.example.com', 'https://app.example.com/admin?tab=home', 'https://internal.local'];
    Machine::factory()->for($workspace)->create(['website_directory' => collect($urls)->mapWithKeys(fn ($url) => [
        $url => ['url' => $url, 'name' => null, 'note' => null, 'standalone' => true],
    ])->all()]);
    $url = $workspace->url('/websites');
    $this->actingAs($workspace->owner)->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('websites.0.iconPending', true)->where('websites.2.iconPending', false));
    Queue::assertPushed(RefreshWebsiteIcon::class, 1);
    Queue::assertPushed(RefreshWebsiteIcon::class, fn ($job) => $job->origin === 'https://app.example.com');
    $icon = WebsiteIconImage::encode($this->svg);
    Cache::put((new RefreshWebsiteIcon($urls[0]))->uniqueId(), ['url' => $icon, 'refresh' => now()->addDay()->timestamp]);
    $this->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('websites.0.iconUrl', $icon)->where('websites.1.iconUrl', $icon)
        ->where('websites.0.iconPending', false)->where('websites.2.iconUrl', null));
    Queue::assertPushed(RefreshWebsiteIcon::class, 1);
    Http::assertNothingSent();
});

test('site icons follow public redirects, resolve relative paths and reuse a good icon after a failure', function () {
    Http::fake([
        'https://site.example.org' => Http::response('', 302, ['Location' => '/ui/']),
        'https://site.example.org/ui/' => Http::response('<link rel="shortcut icon" href="./site.svg">'),
        'https://site.example.org/ui/site.svg' => Http::sequence()->push($this->svg)->pushStatus(503),
        '*' => Http::response('<html>not an icon</html>'),
    ]);
    $job = new RefreshWebsiteIcon('https://site.example.org');
    $fetcher = app(WebsiteIconFetcher::class);
    $job->handle($fetcher);
    $job->handle($fetcher);
    Http::assertSentCount(3);
    $value = Cache::get($job->uniqueId())['url'];
    expect($value)->toStartWith('data:image/svg+xml;base64,');
    $this->travel(25)->hours();
    $job->handle($fetcher);
    Http::assertSentCount(7);
    expect(Cache::get($job->uniqueId())['url'])->toBe($value);
});

test('inline icons and relative web manifest images work without guessing filenames', function () {
    Http::fake([
        'https://inline.example.org' => Http::response('<link rel="icon" href="data:image/svg+xml;base64,'.base64_encode($this->svg).'">'),
        'https://manifest.example.org' => Http::response('<link rel="manifest" href="/assets/site.webmanifest">'),
        'https://manifest.example.org/assets/site.webmanifest' => Http::response(['icons' => [['src' => 'icon.svg']]]),
        'https://manifest.example.org/assets/icon.svg' => Http::response($this->svg),
    ]);
    $fetcher = app(WebsiteIconFetcher::class);
    foreach (['inline', 'manifest'] as $name) {
        expect($fetcher->fetch("https://$name.example.org"))->toStartWith('data:image/svg+xml;base64,');
    }
    Http::assertSentCount(4);
});

test('private redirects, oversized files and active content are rejected and misses are cached', function () {
    Http::fake([
        'https://site.example.org' => Http::response('', 302, ['Location' => 'https://private.example.com']),
        'https://site.example.org/favicon.ico' => Http::response(str_repeat('x', 300000)),
    ]);
    $job = new RefreshWebsiteIcon('https://site.example.org');
    $job->handle(app(WebsiteIconFetcher::class));
    $job->handle(app(WebsiteIconFetcher::class));
    Http::assertSentCount(2);
    expect(Cache::get($job->uniqueId())['url'])->toBeNull();
    expect(WebsiteIconImage::encode('<svg><text x="0" y="10">A</text></svg>'))->toStartWith('data:image/svg+xml;base64,');
    foreach (['<svg onload="go()"/>', '<svg><text onclick="go()">A</text></svg>', '<svg><script/></svg>', '<svg><use href="https://example.com"/></svg>', '<html/>'] as $bad) {
        expect(WebsiteIconImage::encode($bad))->toBeNull();
    }
});
