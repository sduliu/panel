<?php

use App\Support\SchedulerHeartbeat;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;

try {
    require '/app/vendor/autoload.php';
    $app = require '/app/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    $beat = Cache::get(SchedulerHeartbeat::KEY);
    exit(is_numeric($beat) && (int) $beat > time() - 180 ? 0 : 1);
} catch (Throwable) {
    exit(1);
}
