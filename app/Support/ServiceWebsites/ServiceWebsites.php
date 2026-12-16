<?php

namespace App\Support\ServiceWebsites;

use App\Models\Machine;
use App\Support\Deploys\AppReleases;
use App\Support\Deploys\ServiceLabels;
use App\Support\Deploys\ServiceLinks;
use App\Support\Traffic\ExistingSites;

/**
 * @phpstan-import-type Site from ExistingSites
 * @phpstan-import-type Route from WebsiteReport
 *
 * @phpstan-type Website array{url: string, host: string, source: 'manual'|'discovered', canMonitor: bool, localCheck?: bool, via?: string, iconUrl?: string|null, title?: string|null}
 */
final class ServiceWebsites
{
    /** @var list<Site> */
    private readonly array $sites;

    /** @var array<string, list<Route>> */
    private readonly array $routes;

    public function __construct(private readonly Machine $machine)
    {
        $this->sites = ExistingSites::available($machine) ? ExistingSites::all($machine) : [];
        $this->routes = WebsiteReport::byContainer($machine);
    }

    /**
     * @param  array<string, mixed>  $service
     * @return list<Website>
     */
    public function links(array $service): array
    {
        $links = [];
        $manualHosts = [];
        foreach (ServiceLinks::for($this->machine, $service) as $url) {
            $address = WebsiteAddress::parse($url);
            if ($address !== null) {
                $manualHosts[$address->host] = true;
                $links[WebsiteAddress::target($address->url)] ??= self::link($address, 'manual');
            }
        }
        $name = strtolower((string) ($service['name'] ?? ''));
        $container = ExistingSites::containerOf($service);
        if ($container === null && in_array($name, ['docker', 'dockerd', 'docker.service', 'docker.socket'], true)) {
            return array_values($links);
        }
        $routes = $this->routes[$container ?? ''] ?? [];
        if ($container === null) {
            foreach ($service['ports'] ?? [] as $port) {
                array_push($routes, ...($this->routes['port:'.$port] ?? []));
            }
        }
        foreach ($routes as $route) {
            $address = WebsiteAddress::parse($route['url']);
            if ($address !== null) {
                $links[$address->url] ??= self::reported($address, $route);
                $links[$address->url]['iconUrl'] = $route['iconUrl'] ?? null;
                $links[$address->url]['localCheck'] = self::localCheck($address, $route);
            }
        }
        // nginx-ui may have its own Serve route, but it only manages the other configs.
        if ($container === null && in_array($name, ['nginx-ui', 'nginx-ui.service'], true)) {
            return array_values($links);
        }
        $matches = ExistingSites::forService($this->machine, $service, $this->sites);
        $sites = $matches['sites'];
        // A container can run its own web server and be the upstream of a host proxy.
        if ($matches['serves'] && ExistingSites::containerOf($service) !== null) {
            foreach ($this->sites as $site) {
                if (! ExistingSites::serves($service, $site) && ExistingSites::ties($service, $site)) {
                    $sites[] = $site;
                }
            }
        }
        foreach ($sites as $site) {
            if ($site['shared'] || $site['catchAll'] || $site['manual']) {
                continue;
            }
            foreach ($site['names'] as $name) {
                $address = WebsiteAddress::discovered($name);
                if ($address !== null && ! isset($manualHosts[$address->host])) {
                    $links[WebsiteAddress::target($address->url)] ??= self::link($address, 'discovered');
                }
            }
        }

        return array_values($links);
    }

    /**
     * Keep the strongest service association for each HTTP target on this machine.
     *
     * @return array<string, array{link: Website, service: array<string, mixed>|null, name: string, rank: int}>
     */
    public function directory(): array
    {
        $byHost = [];
        foreach ($this->sites as $site) {
            if ($site['shared'] || $site['catchAll'] || $site['manual']) {
                continue;
            }
            foreach ($site['names'] as $name) {
                $address = WebsiteAddress::discovered($name);
                if ($address !== null) {
                    $byHost[$address->host][] = $site;
                }
            }
        }
        $rows = [];
        foreach (AppReleases::visible($this->machine) as $service) {
            if (! is_string($service['key'] ?? null)) {
                continue;
            }
            foreach ($this->links($service) as $link) {
                $target = WebsiteAddress::target($link['url']);
                $name = ServiceLabels::display($this->machine, $service);
                if (isset($link['title']) && ! isset($service['label'])) {
                    $name = $link['title'];
                }
                $rank = isset($link['via']) ? 4 : 0;
                if ($link['source'] === 'manual') {
                    $rank = 5;
                }
                $config = null;
                foreach ($byHost[$link['host']] ?? [] as $site) {
                    if (ExistingSites::serves($service, $site)) {
                        if (count($site['names']) === 1) {
                            $config ??= $site['configs'][0] ?? null;
                        }
                    } elseif (in_array(ExistingSites::containerOf($service), $site['apps'], true)) {
                        $rank = max($rank, 4);
                    } elseif (ExistingSites::ties($service, $site)) {
                        $rank = max($rank, isset($service['label']) ? 3 : 2);
                    }
                }
                if ($rank === 0) {
                    $file = preg_replace('/\.conf$/i', '', basename($config ?? ''));
                    $name = $file && ! in_array($file, ['default', 'nginx', 'Caddyfile', 'httpd'], true)
                        ? $file : explode('.', $link['host'])[0];
                }
                if (! isset($rows[$target]) || $rank > $rows[$target]['rank']) {
                    $rows[$target] = compact('link', 'service', 'name', 'rank');
                }
            }
        }
        // A Serve proxy can also front a process absent from the service inventory.
        foreach ($this->routes as $routes) {
            foreach ($routes as $route) {
                if (isset($route['port']) && ($address = WebsiteAddress::parse($route['url'])) !== null) {
                    $rows[$address->url] ??= [
                        'service' => null, 'rank' => 0,
                        'name' => self::reportedTitle($address, $route) ?? $address->host.':'.$route['port'],
                        'link' => self::reported($address, $route),
                    ];
                }
            }
        }
        foreach ($this->machine->website_directory ?? [] as $entry) {
            $address = WebsiteAddress::parse($entry['url']);
            if ($entry['standalone'] && $address !== null) {
                $target = WebsiteAddress::target($address->url);
                $rows[$target] = [
                    'service' => $rows[$target]['service'] ?? null,
                    'name' => $rows[$target]['name'] ?? $address->host,
                    'rank' => $rows[$target]['rank'] ?? 0,
                    'link' => self::link($address, 'manual'),
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  Route  $route
     * @return Website
     */
    private static function reported(WebsiteAddress $address, array $route): array
    {
        return [
            ...self::link($address, 'discovered'),
            'localCheck' => self::localCheck($address, $route),
            'via' => $route['via'], 'title' => self::reportedTitle($address, $route), 'iconUrl' => $route['iconUrl'] ?? null,
        ];
    }

    /** @param Route $route */
    public static function localCheck(WebsiteAddress $address, array $route): bool
    {
        return ! $address->publicCandidate() && in_array($route['via'], ['tailscale', 'docker'], true);
    }

    /** @param Route $route */
    private static function reportedTitle(WebsiteAddress $address, array $route): ?string
    {
        if (! isset($route['port']) || isset($route['title'])) {
            return $route['title'] ?? null;
        }

        return mb_substr(trim((string) parse_url($address->url, PHP_URL_PATH), '/'), 0, 80) ?: null;
    }

    /**
     * @param  'manual'|'discovered'  $source
     * @return Website
     */
    private static function link(WebsiteAddress $address, string $source): array
    {
        return ['url' => $address->url, 'host' => $address->host, 'source' => $source, 'canMonitor' => $address->publicCandidate()];
    }

    /**
     * @param  list<array<string, mixed>>  $services
     * @return list<array<string, mixed>>
     */
    public function withPreviews(array $services): array
    {
        foreach ($services as $index => $service) {
            $links = $this->links($service);
            $services[$index]['website'] = $links === [] ? null : ['url' => $links[0]['url'], 'count' => count($links)];
        }

        return $services;
    }
}
