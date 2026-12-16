<?php

use App\Support\ServiceWebsites\WebsiteAddress;

test('a discovered name must name one concrete website', function (string $name) {
    expect(WebsiteAddress::discovered($name))->toBeNull();
})->with(['', '_', 'default', '*.example.com', '.example.com', '~^api.example.com', 'two..labels', 'bad_host.example.com', 'bad-.example.com', 'one.example.com/path', 'one.example.com:80', 'a.example.com@b.example.com', 'name.example.com..', '127.0.0.1', '[::ffff:127.0.0.1]', '127.1', '0x7f.0x01']);

test('website comparisons normalize the authority but preserve distinct destinations', function () {
    expect(WebsiteAddress::discovered('PORTAL.Example.COM.')?->url)->toBe('https://portal.example.com')
        ->and(WebsiteAddress::discovered('bücher.example.com')?->host)->toBe('xn--bcher-kva.example.com')
        ->and(WebsiteAddress::parse('https://Portal.Example.COM.:443/')?->url)->toBe('https://portal.example.com')
        ->and(WebsiteAddress::parse('HTTP://Portal.Example.COM:8080/Admin/?tab=A#Help')?->url)->toBe('http://portal.example.com:8080/Admin/?tab=A#Help')
        ->and(WebsiteAddress::parse('http://portal.example.com:80/Admin')?->url)->toBe('http://portal.example.com/Admin')
        ->and(WebsiteAddress::parse('https://[2606:4700:4700::1111]/')?->publicCandidate())->toBeTrue();
});

test('website targets ignore fragments and retain encoded hashes in paths and queries', function () {
    $target = 'https://portal.example.com/admin%23console?tab=%23status';
    foreach ([$target, $target.'#cpu', $target.'#memory'] as $url) {
        expect(WebsiteAddress::target($url))->toBe($target);
    }
});

test('only HTTP website links with an unambiguous authority are offered', function (string $value) {
    expect(WebsiteAddress::parse($value))->toBeNull();
})->with(['javascript:void(0)', '//portal.example.com', 'https://', 'ftp://portal.example.com', 'https://user:secret@portal.example.com/', 'http://2130706433', 'https://one.example.com\\@two.example.com', "https://one.example.com/\r\n", 'https://portal.example.com:0', 'https://portal.example.com:65536']);

test('local websites can be opened without offering a public monitor shortcut', function (string $value) {
    expect(WebsiteAddress::parse($value)?->publicCandidate())->toBeFalse();
})->with(['http://localhost', 'http://api.localhost', 'http://node.local', 'http://127.0.0.1:8080', 'https://[::1]', 'http://192.168.1.10', 'http://100.64.1.2', 'http://224.0.0.1', 'https://[ff02::1]']);
