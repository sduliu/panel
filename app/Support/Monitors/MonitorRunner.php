<?php

namespace App\Support\Monitors;

use App\Models\Activity;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorIncident;
use App\Support\StatusPages\StatusSubscriptions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MonitorRunner
{
    public const BATCH = 50;

    public const CERTIFICATE_EVERY_HOURS = 6;

    private const MISSING_LOCAL_CHECK = 'No local check received.';

    public function __construct(
        private readonly MonitorProbe $probe,
        private readonly MonitorAlerts $alerts,
    ) {}

    public function runDue(): int
    {
        $due = Monitor::query()
            ->with('workspace')
            ->where('paused', false)
            ->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
            ->orderBy('next_check_at')
            ->limit(1000)
            ->get()
            ->filter(fn (Monitor $m) => $m->workspace->isActive());

        foreach ($due->chunk(self::BATCH) as $batch) {
            $this->run($batch);
        }

        return $due->count();
    }

    /**
     * @param  Collection<int, Monitor>  $monitors
     */
    public function run(Collection $monitors): void
    {
        [$local, $remote] = $monitors->partition(fn (Monitor $monitor) => $monitor->isLocal());
        foreach ($local as $monitor) {
            $this->applyLocal($monitor, null);
        }
        if ($remote->isEmpty()) {
            return;
        }
        $results = $this->probe->check($remote);

        foreach ($remote as $monitor) {
            if (isset($results[$monitor->id])) {
                $this->apply($monitor, $results[$monitor->id]);
            }
        }
    }

    // A late collector and the scheduler can race. Only one can consume a check window.
    public function applyLocal(Monitor $monitor, ?ProbeResult $result): void
    {
        DB::transaction(function () use ($monitor, $result) {
            $current = Monitor::query()->whereKey($monitor->id)->where('paused', false)
                ->where('local_machine_uid', $monitor->local_machine_uid)
                ->where('probe_machine_uid', $monitor->probe_machine_uid)
                ->where('machine_id', $monitor->machine_id)->where('url', $monitor->url)
                ->lockForUpdate()->first();
            if (! $current?->isLocal() || ! $current->workspace->isActive()) {
                return;
            }
            if ($result === null && $current->next_check_at?->isFuture()) {
                return;
            }
            // Cover the entire signed report window (two minutes of clock skew in either direction).
            if ($result !== null && $current->last_checked_at?->getTimestamp() >= now()->getTimestamp() - 240
                && $current->last_error !== self::MISSING_LOCAL_CHECK) {
                return;
            }
            $this->apply($current, $result ?? ProbeResult::fail(self::MISSING_LOCAL_CHECK));
        });
    }

    public function apply(Monitor $monitor, ProbeResult $result): void
    {
        $now = now();

        MonitorCheck::query()->create([
            'monitor_id' => $monitor->id,
            'checked_at' => $now,
            'ok' => $result->ok,
            'response_ms' => $result->responseMs,
            'status_code' => $result->statusCode,
            'error' => $result->error,
        ]);

        $monitor->recordDay($result->ok, $result->responseMs, $now);
        $monitor->last_checked_at = $now;
        $monitor->last_response_ms = $result->responseMs;
        $monitor->last_error = $result->error;

        if ($result->ok) {
            $wasDown = $monitor->status === 'down';
            if ($monitor->status !== 'up') {
                $monitor->status = 'up';
                $monitor->status_changed_at = $now;
            }
            $monitor->failures = 0;
            $monitor->next_check_at = $now->copy()->addSeconds($monitor->interval_seconds + ($monitor->isLocal() ? Monitor::LOCAL_GRACE : 0));
            $monitor->save();

            if ($wasDown) {
                $incident = $monitor->openIncident()->first();
                $incident?->update(['resolved_at' => $now]);
                Activity::system($monitor->workspace_id, 'monitor.up', $monitor->name, $monitor->machine_id ? $monitor->machine : null, [
                    'monitor_id' => $monitor->id,
                    'seconds' => $incident ? (int) $incident->started_at->diffInSeconds($now) : null,
                ]);
                $this->alerts->recovered($monitor, $incident);
                $this->tellSubscribers($monitor, $incident, down: false);
            }
        } else {
            $monitor->failures++;
            $confirmed = $monitor->failures >= Monitor::CONFIRM_AFTER;
            $goesDown = $confirmed && $monitor->status !== 'down';

            if ($goesDown) {
                $monitor->status = 'down';
                $monitor->status_changed_at = $now;
            }
            $delay = $confirmed ? $monitor->interval_seconds : min(30, $monitor->interval_seconds);
            $monitor->next_check_at = $now->copy()->addSeconds($monitor->isLocal() ? Monitor::LOCAL_INTERVAL + Monitor::LOCAL_GRACE : $delay);
            $monitor->save();

            if ($goesDown) {
                $incident = $monitor->incidents()->create([
                    'started_at' => $now,
                    'cause' => $result->error ?? 'Check failed.',
                ]);
                Activity::system($monitor->workspace_id, 'monitor.down', $monitor->name, $monitor->machine_id ? $monitor->machine : null, [
                    'monitor_id' => $monitor->id,
                    'cause' => $incident->cause,
                ]);
                $this->alerts->down($monitor, $incident);
                $this->tellSubscribers($monitor, $incident, down: true);
            }
        }

        $this->certificate($monitor);
    }

    private function tellSubscribers(Monitor $monitor, ?MonitorIncident $incident, bool $down): void
    {
        if ($monitor->machine?->inMaintenance()) {
            return;
        }
        StatusSubscriptions::outage($monitor, $incident, $down);
    }

    private function certificate(Monitor $monitor): void
    {
        if ($monitor->isLocal() || ! config('monitors.check_certificates') || ! $monitor->isHttps()) {
            return;
        }
        if ($monitor->ssl_checked_at !== null && $monitor->ssl_checked_at->gt(now()->subHours(self::CERTIFICATE_EVERY_HOURS))) {
            return;
        }

        $expires = $this->probe->certificateExpiry($monitor);
        $monitor->ssl_checked_at = now();
        if ($expires !== null) {
            $monitor->ssl_expires_at = $expires;
        }

        $soon = $monitor->ssl_expires_at !== null && $monitor->ssl_expires_at->lt(now()->addDays(Monitor::SSL_WARN_DAYS));
        if (! $soon) {
            $monitor->ssl_alerted_at = null;
        } elseif ($monitor->ssl_alerted_at === null && ! $monitor->muted()) {
            $monitor->ssl_alerted_at = now();
            $monitor->save();
            $this->alerts->certificateExpiring($monitor);

            return;
        }

        $monitor->save();
    }
}
