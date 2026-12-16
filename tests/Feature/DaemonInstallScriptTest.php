<?php

use App\Models\DaemonEnrolment;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\DaemonCertificateAuthority;
use App\Support\Machines\MachinePolicies;
use App\Support\ServiceWebsites\WebsiteReport;
use Illuminate\Support\Str;

test('the default self-hosted installer bundles the exact collector and runs it after enrolment', function () {
    config(['serveros.edition' => 'self-hosted']);
    Workspace::factory()->create();
    $script = $this->get('/install.sh')->assertOk()->getContent();
    expect($script)->toContain("<<'WEBSITE_COLLECTOR'\n".WebsiteReport::collector()."WEBSITE_COLLECTOR\n")
        ->toContain('/api/website-reports/setup', 'OnUnitActiveSec=5min', 'systemctl enable --now serveros-websites.timer')
        ->not->toContain('__WEBSITE_COLLECTOR__')
        ->and(strpos($script, '"${enrol[@]}" </dev/null'))->toBeLessThan(strpos($script, '( install_websites )'));

    config(['serveros.edition' => 'cloud']);
    expect($this->get('/install.sh')->assertOk()->getContent())->not->toContain('install_websites()');
});

test('a successful self-hosted enrolment provides a single machine-specific website configuration', function () {
    config(['serveros.edition' => 'self-hosted', 'daemon.panel_url' => 'https://panel.example.com/']);
    $workspace = Workspace::factory()->create();
    $token = bin2hex(random_bytes(32));
    DaemonEnrolment::create([
        'workspace_id' => $workspace->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes(15),
    ]);
    $this->mock(DaemonCertificateAuthority::class, function ($mock) {
        $mock->shouldReceive('sign')->once()->andReturn(['serial' => '1234', 'certificate' => 'cert']);
        $mock->shouldReceive('certificate')->once()->andReturn('ca');
    });
    $uid = $this->postJson('/api/daemon/enrol', [
        'token' => $token, 'csr' => 'csr', 'daemon_version' => 'v0.1.1', 'protocol_majors' => [1], 'facts' => ['hostname' => 'new-node'],
    ])->assertCreated()->json('machine_id');
    $machine = Machine::where('uid', $uid)->sole();
    $setup = fn (string $value) => $this->call('POST', '/api/website-reports/setup', content: $value);
    $claim = hash('sha256', 'serveros-websites:'.$token);
    $setup($token)->assertForbidden();
    $setup($claim)->assertOk()->assertExactJson([
        'endpoint' => 'https://panel.example.com/api/website-reports/'.$uid,
        'key' => WebsiteReport::signingKey($machine),
    ]);
    $setup($claim)->assertForbidden();
});

test('website setup expires and follows the machine policy and connection state', function () {
    config(['serveros.edition' => 'self-hosted']);
    $machine = Machine::factory()->create(['uid' => (string) Str::uuid()]);
    $offer = function () use ($machine) {
        $token = bin2hex(random_bytes(32));
        WebsiteReport::offer($machine, $token);
        $claim = hash('sha256', 'serveros-websites:'.$token);

        return fn () => $this->call('POST', '/api/website-reports/setup', content: $claim);
    };
    $expired = $offer();
    $this->travel(11)->minutes();
    $expired()->assertForbidden();
    MachinePolicies::for($machine)->update(['discovery' => false]);
    $offer()()->assertNoContent();
    $pending = $offer();
    $machine->forceFill(['disconnected_at' => now()])->save();
    $pending()->assertForbidden();
});

test('the installer points at this panel and its release feed', function () {
    config()->set('daemon.install_url', 'https://panel.example.com/install.sh');
    config()->set('daemon.panel_url', 'https://panel.example.com/');
    config()->set('daemon.releases_url', 'https://releases.example.com');

    $script = $this->get('/install.sh')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->getContent();

    expect($script)->toStartWith("#!/usr/bin/env bash\n")
        ->toContain('curl -fsSL https://panel.example.com/install.sh | sudo bash -s -- --token=ENROL_TOKEN')
        ->toContain('PANEL="${SERVEROS_PANEL:-https://panel.example.com}"')
        ->toContain('RELEASES="${SERVEROS_RELEASES:-https://releases.example.com}"')
        ->not->toContain('__SERVEROS_')
        ->not->toContain('serveros.com');
});

test('an address that could break out of the script is left out, so it asks for --panel', function () {
    config()->set('daemon.panel_url', 'https://x.example.com/"; rm -rf / #');

    expect($this->get('/install.sh')->assertOk()->getContent())
        ->toContain('PANEL="${SERVEROS_PANEL:-}"')
        ->toContain('[ -n "$PANEL" ] || fail "no panel address.');
});

test('a package can serve its own installer', function () {
    $own = tempnam(sys_get_temp_dir(), 'install');
    file_put_contents($own, "#!/bin/sh\necho ours\n");
    config()->set('daemon.install_script', $own);

    expect($this->get('/install.sh')->assertOk()->getContent())->toBe("#!/bin/sh\necho ours\n");
});

test('the installer checks the release signature with this panel’s key before installing', function () {
    config()->set('daemon.release_pubkey', str_repeat('AB', 32));

    $script = $this->get('/install.sh')->assertOk()->getContent();

    expect($script)->toContain('RELEASE_KEY="'.str_repeat('ab', 32).'"')
        ->and(strpos($script, 'openssl pkeyutl -verify'))->toBeLessThan(strpos($script, 'install -m 0755'));
});

test('a release key that isn’t one is left out of the installer', function () {
    config()->set('daemon.release_pubkey', 'ab"; rm -rf / #');

    expect($this->get('/install.sh')->assertOk()->getContent())->toContain('RELEASE_KEY=""');
});
