<?php

namespace App\Http\Controllers\ServiceWebsites;

use App\Models\Workspace;
use App\Support\Deploys\AppReleases;
use App\Support\Deploys\ServiceLabels;
use App\Support\ServiceWebsites\ServiceWebsites;
use App\Support\ServiceWebsites\WebsiteMonitors;
use Inertia\Inertia;
use Inertia\Response;

final class WebsitesController
{
    public function __invoke(Workspace $workspace): Response
    {
        return Inertia::render('workspace/Websites', [
            'workspace' => $workspace->toPageProps(),
            'websites' => fn () => $this->rows($workspace),
            'websiteMonitorSettings' => fn () => WebsiteMonitors::settings($workspace),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function rows(Workspace $workspace): array
    {
        $monitors = new WebsiteMonitors($workspace);
        $rows = [];
        foreach ($workspace->countedMachines()->orderBy('name')->orderBy('id')->get() as $machine) {
            $websites = new ServiceWebsites($machine);
            foreach (AppReleases::visible($machine) as $service) {
                if (! is_string($service['key'] ?? null)) {
                    continue;
                }
                $links = $websites->links($service);
                if ($links === []) {
                    continue;
                }
                $key = isset($service['app']) ? 'app:'.$service['app'] : $service['key'];
                $href = route('workspace.machines.services.show', ['workspace' => $workspace->slug, 'machine' => $machine->id, 'service' => $key]);
                $name = ServiceLabels::display($machine, $service);
                foreach ($monitors->forLinks($links, $machine->id) as $link) {
                    $rows[] = [
                        ...$link,
                        'machineId' => $machine->id,
                        'machineName' => $machine->name,
                        'serviceName' => $name,
                        'serviceHref' => $href,
                    ];
                }
            }
        }

        return $rows;
    }
}
