<?php

namespace App\Providers;

use App\Http\Controllers\ServiceWebsites\WebsitesController;
use App\Support\Extensions\Extensions;
use App\Support\Extensions\NavItem;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ServiceWebsiteServiceProvider extends ServiceProvider
{
    public function boot(Extensions $extensions): void
    {
        $extensions->routes(Extensions::WORKSPACE, function (): void {
            Route::get('websites', WebsitesController::class)->name('workspace.websites.index');
            Route::put('websites', [WebsitesController::class, 'save'])->name('workspace.websites.save');
        });
        $extensions->addNavItem(new NavItem(
            key: 'websites', label: 'Website directory', icon: 'globe', path: '/websites',
            group: 'operations', components: ['workspace/Websites'],
        ));
    }
}
