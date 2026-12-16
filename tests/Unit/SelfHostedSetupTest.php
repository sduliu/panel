<?php

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

function selfHostedFile(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);
}

test('the gateway can’t read Caddy’s data, where its private keys are', function () {
    $compose = Yaml::parse(selfHostedFile('docker/self-hosted/compose.yaml'));

    expect(collect($compose['services']['gateway']['volumes'])->filter(fn (string $volume) => str_starts_with($volume, 'caddy-data:')))->toBeEmpty()
        ->and(selfHostedFile('docs/self-hosting.md'))->not->toContain('GATEWAY_PANEL_CA=/data/');
});

test('Redis asks for the password the install sets, and the panel sends it', function () {
    $compose = Yaml::parse(selfHostedFile('docker/self-hosted/compose.yaml'));

    expect(implode(' ', $compose['services']['redis']['command']))->toContain('--requirepass')
        ->and($compose['x-panel']['environment'])->toHaveKey('REDIS_PASSWORD')
        ->and(selfHostedFile('docker/self-hosted/install.sh'))->toContain('REDIS_PASSWORD=%s')
        ->and(selfHostedFile('docker/self-hosted/serveros-panel'))->toContain('set_env REDIS_PASSWORD');
});

test('the gateway is built from the daemon commit the panel is tested with', function () {
    expect(selfHostedFile('docker/self-hosted/Dockerfile'))->toMatch('/ARG DAEMON_COMMIT=[0-9a-f]{40}\n/')
        ->toContain('rev-parse HEAD)" = "${DAEMON_COMMIT}"');
});

test('the plain-server steps keep the code out of the web server user’s hands', function () {
    $docs = selfHostedFile('docs/self-hosting.md');

    expect($docs)->not->toContain("build it, as the web server's user")
        ->not->toContain("then as the web server's user in the panel's folder")
        ->toContain('chown -R www-data:www-data storage bootstrap/cache .env')
        ->toContain('composer install --no-dev --optimize-autoloader --no-scripts')
        ->toContain('sudo -u www-data php artisan package:discover');
});

test('a self-hosted panel needs one DNS record, and nothing asks for a wildcard', function () {
    $script = selfHostedFile('docker/self-hosted/install.sh');

    expect($script)->not->toContain('*.$DOMAIN')
        ->not->toContain('*.panel.example.com')
        ->not->toContain('serveros-check-')
        ->and(selfHostedFile('README.md'))->not->toContain('*.panel.example.com')
        ->and(selfHostedFile('docs/self-hosting.md'))->toContain("there's no wildcard record to add");
});

test('without a domain the installer uses a name made from the server’s address', function () {
    $script = selfHostedFile('docker/self-hosted/install.sh');
    preg_match_all('/^(?:is_ipv4|ip_domain)\(\) .*$/m', $script, $functions);
    expect($functions[0])->toHaveCount(2);

    $run = function (string $call) use ($functions): string {
        $bash = new Process(['bash', '-s']);
        $bash->setInput(implode("\n", $functions[0])."\n".$call."\n");

        return trim($bash->mustRun()->getOutput());
    };

    expect($run('ip_domain 203.0.113.10'))->toBe('203-0-113-10.sslip.io')
        ->and($run('ip_domain 2a01:4f8:c17:b8f::2'))->toBe('2a01-4f8-c17-b8f--2.sslip.io')
        ->and($run('is_ipv4 203.0.113.10 && echo yes'))->toBe('yes')
        ->and($run('is_ipv4 panel.example.com || echo no'))->toBe('no')
        ->and($script)->toContain('[ "$IP_DOMAIN" = 1 ] && [ -z "$EMAIL" ]')
        ->toContain('serveros-panel domain panel.example.com');
});

test('the docs only run commands in containers the compose file defines', function () {
    $compose = Yaml::parse(selfHostedFile('docker/self-hosted/compose.yaml'));
    preg_match_all('/docker compose exec ([a-z0-9-]+)/', selfHostedFile('docs/self-hosting.md'), $matches);

    expect($matches[1])->not->toBeEmpty()
        ->and(array_values(array_unique(array_diff($matches[1], array_keys($compose['services'])))))->toBeEmpty();
});

test('the panel command moves an install to another domain', function () {
    $panel = selfHostedFile('docker/self-hosted/serveros-panel');

    expect($panel)->toContain('domain) domain "$@" ;;')
        ->toContain('set_env SERVEROS_DOMAIN "$name"')
        ->toContain('serveros-panel domain <name> [email]')
        ->and(selfHostedFile('docs/self-hosting.md'))->toContain('serveros-panel domain panel.example.com you@example.com');
});

test('the panel services reap child processes and scheduler health is observable', function () {
    $compose = Yaml::parse(selfHostedFile('docker/self-hosted/compose.yaml'));

    expect($compose['x-panel']['init'])->toBeTrue()
        ->and($compose['services']['gateway']['init'])->toBeTrue()
        ->and($compose['services']['scheduler']['healthcheck']['test'])->toContain('/app/docker/self-hosted/scheduler-healthcheck.php')
        ->and(selfHostedFile('docker/self-hosted/scheduler-healthcheck.php'))->toContain('SchedulerHeartbeat::KEY')->toContain('Cache::get')
        ->and(selfHostedFile('docker/self-hosted/compose.yaml'))->toContain("DAEMON_COMMANDS_ENABLED: '\${DAEMON_COMMANDS_ENABLED:-true}'");
});

test('the community image smoke checks readiness after starting Compose', function () {
    expect(selfHostedFile('.github/scripts/smoke-community-image.sh'))
        ->toContain('up -d', 'docker inspect --format')
        ->toContain('CADDY_GLOBAL_OPTIONS=local_certs', 'GATEWAY_PANEL_CA=/gateway/panel-ca.crt')
        ->not->toMatch('/\bup\b[^\n]* --wait\b/');
});

test('self-hosted ports bind through variables and the gateway uses the panel HTTPS alias', function () {
    $compose = Yaml::parse(selfHostedFile('docker/self-hosted/compose.yaml'));

    expect($compose['services']['web']['ports'][0])->toBe('${HTTP_BIND:+${HTTP_BIND}:}${HTTP_PORT:-80}:80')
        ->and($compose['services']['gateway']['ports'][0])->toBe('${GATEWAY_BIND:+${GATEWAY_BIND}:}${GATEWAY_PORT:-8443}:8443')
        ->and($compose['services']['gateway']['environment']['GATEWAY_PANEL_URL'])->toBe('${GATEWAY_PANEL_URL:-https://${SERVEROS_DOMAIN}}')
        ->and($compose['services']['web']['networks']['default']['aliases'])->toContain('${SERVEROS_DOMAIN}')
        ->and($compose['services']['gateway']['environment']['GATEWAY_PANEL_CA'])->toBe('${GATEWAY_PANEL_CA:-}')
        ->and(implode("\n", $compose['services']['web']['ports']))->not->toMatch('/(?:^|:)8080(?:\/\w+)?$/m')
        ->and(selfHostedFile('docker/self-hosted/Caddyfile'))->toContain('http://:8080 {
	import panel
}')
        ->and(selfHostedFile('docker/self-hosted/install.sh'))->not->toContain('normalize_port_bindings')
        ->toContain('HTTP_BIND:+')
        ->toContain('set_env HTTP_PORT 127.0.0.1:18080')
        ->toContain('ensure_gateway_port_compatible')
        ->and(selfHostedFile('docker/self-hosted/serveros-panel'))->not->toContain('normalize_port_bindings')
        ->toContain('adapt_port_config');
});

test('community images carry their upstream version so the panel updater can use them', function () {
    $workflow = selfHostedFile('.github/workflows/community-image.yml');

    expect($workflow)->toContain('upstream_version:')
        ->toContain('UPSTREAM_VERSION: ${{ inputs.upstream_version }}')
        ->toContain('--tag "$IMAGE:$UPSTREAM_VERSION"')
        ->and(selfHostedFile('.github/scripts/smoke-community-image.sh'))->toContain('VERSION mismatch')
        ->toContain('Disposable compose startup')
        ->toContain('other-prefix')
        ->and(selfHostedFile('docker/self-hosted/serveros-panel'))->toContain('docker manifest inspect "$candidate"')
        ->toContain('carries $pulled, not ${version#v}');
});
