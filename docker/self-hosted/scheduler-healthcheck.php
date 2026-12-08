<?php

try {
    $redis = new Redis;
    if (! $redis->connect(getenv('REDIS_HOST') ?: 'redis', (int) (getenv('REDIS_PORT') ?: 6379), 2)) {
        exit(1);
    }
    $password = getenv('REDIS_PASSWORD');
    if (is_string($password) && $password !== '' && ! $redis->auth($password)) {
        exit(1);
    }

    $latest = 0;
    foreach ((array) $redis->keys('*system:scheduler-heartbeat') as $key) {
        $beat = $redis->get($key);
        if (is_numeric($beat)) {
            $latest = max($latest, (int) $beat);
        }
    }

    exit($latest > time() - 180 ? 0 : 1);
} catch (Throwable) {
    exit(1);
}
