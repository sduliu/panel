<?php

namespace App\Support\Deploys;

use App\Models\Machine;
use Illuminate\Support\Facades\DB;

final class ServiceLinks
{
    /**
     * @param  array<string, mixed>  $service
     * @return list<string>
     */
    public static function for(Machine $machine, array $service): array
    {
        return $machine->service_links[ServiceLabels::identity($service)] ?? [];
    }

    /**
     * @param  array<string, mixed>  $service
     * @param  list<string>  $urls
     */
    public static function set(Machine $machine, array $service, array $urls): void
    {
        DB::transaction(function () use ($machine, $service, $urls): void {
            $locked = Machine::query()->lockForUpdate()->findOrFail($machine->id);
            $links = $locked->service_links ?? [];
            $identity = ServiceLabels::identity($service);
            if ($urls === []) {
                unset($links[$identity]);
            } else {
                $links[$identity] = array_values(array_unique($urls));
            }
            $locked->forceFill(['service_links' => $links ?: null])->save();
        });
        $machine->refresh();
    }
}
