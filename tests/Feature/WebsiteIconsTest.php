<?php

use App\Jobs\RefreshWebsiteIcon;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Monitors\HostResolver;
use App\Support\ServiceWebsites\WebsiteIconFetcher;
use App\Support\ServiceWebsites\WebsiteIconImage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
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
    foreach (['<svg onload="go()"/>', '<svg><script/></svg>', '<svg><use href="https://example.com"/></svg>', '<html/>'] as $bad) {
        expect(WebsiteIconImage::encode($bad))->toBeNull();
    }
});
