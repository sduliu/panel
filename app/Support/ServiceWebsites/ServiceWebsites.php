<?php

namespace App\Support\ServiceWebsites;

use App\Models\Machine;
use App\Support\Deploys\ServiceLinks;
use App\Support\Traffic\ExistingSites;

/**
 * @phpstan-import-type Site from ExistingSites
 *
 * @phpstan-type Website array{url: string, host: string, source: 'manual'|'discovered', canMonitor: bool}
 */
final class ServiceWebsites
{
    /** @var list<Site> */
    private readonly array $sites;

    public function __construct(private readonly Machine $machine)
    {
        $this->sites = ExistingSites::available($machine) ? ExistingSites::all($machine) : [];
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
        foreach (ExistingSites::forService($this->machine, $service, $this->sites)['sites'] as $site) {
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
