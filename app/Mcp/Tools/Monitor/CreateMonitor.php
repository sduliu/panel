<?php

namespace App\Mcp\Tools\Monitor;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\Monitor;
use App\Support\Monitors\MonitorRunner;
use App\Support\Monitors\MonitorSettings;
use Closure;
use Illuminate\Support\Facades\Validator;

use function Illuminate\Support\defer;

final class CreateMonitor extends Tool
{
    public function name(): string
    {
        return 'create_monitor';
    }

    public function title(): string
    {
        return 'Add an uptime monitor';
    }

    public function description(): string
    {
        return 'Adds an uptime monitor that ServerOS checks from outside your machines, or from a managed Tailscale probe machine when probe_machine is given. type http checks a URL (up: any 2xx or 3xx answer, or exactly expected_status; keyword, if given, must be on the page); type tcp checks that host:port accepts connections. Give url for http, or host and port for tcp (type is taken from that when left out). '
            .'interval defaults to every minute (or the plan’s shortest, if that’s longer), timeout to 10 s, alerts to on, and name to the URL’s hostname (or host:port). For an internal Tailscale target (https://*.ts.net or a Tailscale IP), pass probe_machine and ServerOS checks it across Tailscale every 5 minutes (interval 300, timeout 5, no keyword). Two failed checks in a row count as down: an incident opens and alerts go out (see get_alert_settings); the first passing check closes it. Without probe_machine, the address must be reachable from the internet: private and internal addresses are refused, and the plan limits how many monitors there are and how often they’re checked. '
            .'The first check runs within a few seconds of adding it (or within 5 minutes for a Tailscale probe): call get_monitor a little later to see it. Returns the new monitor.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            ...MonitorInput::properties(),
            'probe_machine' => Schema::machine('For an internal Tailscale target (https://*.ts.net or a Tailscale IP): the managed machine, by id or name, that probes it across Tailscale every 5 minutes instead of the panel.'),
        ]);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function openWorld(): bool
    {
        return true;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        Monitors::throttle($context, 'create', 30, 'That’s a lot of monitors added in a minute.');
        $workspace = $context->workspace;
        if (($full = MonitorSettings::limitReached($workspace)) !== null) {
            throw new ToolError($full);
        }

        $input = MonitorInput::from($context, $arguments);
        if (array_key_exists('probe_machine', $arguments) && $arguments['probe_machine'] !== null) {
            Validator::make($arguments, [
                'probe_machine' => [function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) && ! is_int($value)) {
                        $fail('The probe_machine must be an id or a name.');
                    }
                }],
            ])->validate();
            $probe = trim((string) $arguments['probe_machine']);
            if ($probe !== '') {
                $input['local'] = true;
                $input['probe_id'] = $context->machine($probe)->id;
                if (! array_key_exists('interval', $arguments)) {
                    $input['interval'] = Monitor::LOCAL_INTERVAL;
                }
                if (! array_key_exists('timeout', $arguments)) {
                    $input['timeout'] = 5;
                }
            }
        }

        $data = app(MonitorSettings::class)->validate($input, $workspace);

        $local = $data['local_machine_uid'] !== null || $data['probe_machine_uid'] !== null;
        $monitor = $workspace->monitors()->create([
            ...$data,
            'status' => 'pending',
            'next_check_at' => $local ? now()->addSeconds(Monitor::LOCAL_INTERVAL + Monitor::LOCAL_GRACE) : now(),
        ]);
        $context->record('monitor.add', $monitor->name, $monitor->machine, ['target' => $monitor->target()]);

        if (! $monitor->isLocal()) {
            $runner = app(MonitorRunner::class);
            defer(fn () => $runner->run(collect([$monitor->fresh(['workspace'])])));
        }

        return [
            'monitor' => Monitors::detail($monitor->fresh('machine'), $context),
            'note' => $monitor->isLocal()
                ? "Added {$monitor->name}. It is checked across Tailscale every 5 minutes: call get_monitor after the next report."
                : "Added {$monitor->name}. The first check runs within a few seconds: call get_monitor to see it.",
        ];
    }
}
