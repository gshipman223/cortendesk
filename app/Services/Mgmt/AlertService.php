<?php

// Modified by GIA Consulting: GIA RD remote management, email alerts.

namespace App\Services\Mgmt;

use App\Console\Commands\CheckDeviceNotifications;
use App\Models\Device;
use App\Models\MgmtAlertEvent;
use App\Models\MgmtAlertRule;
use App\Models\MgmtAlertState;
use App\Models\MgmtJob;
use App\Models\MgmtSetting;
use App\Models\MgmtTelemetryLatest;
use App\Models\User;
use App\Services\AppriseNotifications;
use App\Services\Mgmt\Mail\AlertDigestMail;
use App\Services\Mgmt\Mail\AlertMail;
use App\Services\MailSettings;
use Illuminate\Database\QueryException;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Rule evaluation, de-duplication and email delivery for management alerts.
 *
 * State rules (offline, disk, CPU, RAM, reboot, service, event log) open one
 * event per (rule, device) and keep it open until the condition clears; the
 * open email goes once, the recovery email once. One-shot rules (job failed,
 * device enrolled, admin action) record a resolved event and email it.
 * Snoozed events stay silent; quiet hours defer the email; digest rules
 * never email immediately and are summarised once a day.
 */
class AlertService
{
    /** Labels used in subjects. */
    public const TYPE_LABELS = [
        'offline' => 'Device offline',
        'disk_low' => 'Low disk space',
        'job_failed' => 'Job failed',
        'device_enrolled' => 'Device enrolled for management',
        'admin_action' => 'Admin action on device',
        'cpu_high' => 'High CPU',
        'mem_high' => 'High memory',
        'reboot_required' => 'Reboot required',
        'service_stopped' => 'Service stopped',
        'event_log_match' => 'Event log match',
    ];

    public const ONE_SHOT = ['job_failed', 'device_enrolled', 'admin_action'];

    public static function typeLabel(string $type): string
    {
        $label = Labels::alertType($type);

        return $label !== $type ? $label : (self::TYPE_LABELS[$type] ?? $type);
    }

    // ----------------------------------------------------------- one-shot ---

    public function securityEvent(string $type, Device $device, string $message, ?string $value = null): void
    {
        // Raised by a client admin's action (docs/gia/TENANTS.md)? The rules are global and
        // the event is system bookkeeping, so evaluate outside the tenant scope: the
        // super-admins' "admin action" alerts must fire for client admins too.
        $ctx = \App\Services\Tenants\TenantContext::get();
        if ($ctx->active()) {
            $ctx->withoutTenant(fn () => $this->securityEvent($type, $device, $message, $value));

            return;
        }
        try {
            foreach ($this->rulesFor($type, $device) as $rule) {
                $this->oneShot($rule, $device, $message, $value);
            }
            if (MgmtSetting::get('apprise_forward', '0') === '1') {
                app(AppriseNotifications::class)->sendAfterResponse('security.alarm', self::typeLabel($type),
                    CheckDeviceNotifications::deviceLabel($device).': '.$message, 'mgmt:'.$type.':'.$device->rustdesk_id, $device);
            }
        } catch (\Throwable $e) {
            // An alert must never break the action that triggered it.
            Log::warning('mgmt alert failed: '.$e->getMessage());
        }
    }

    public function jobFinished(MgmtJob $job): void
    {
        if (! in_array($job->state, ['failed', 'timed_out', 'rejected'], true) || $job->device === null) {
            return;
        }
        try {
            $exit = $job->exit_code !== null ? " exit {$job->exit_code}" : '';
            $why = $job->reason ? " ({$job->reason})" : '';
            foreach ($this->rulesFor('job_failed', $job->device) as $rule) {
                $this->oneShot($rule, $job->device, "{$job->action} {$job->state}{$exit}{$why}, job {$job->ulid}", $job->state);
            }
        } catch (\Throwable $e) {
            Log::warning('mgmt alert failed: '.$e->getMessage());
        }
    }

    private function oneShot(MgmtAlertRule $rule, Device $device, string $message, ?string $value): void
    {
        $event = MgmtAlertEvent::create([
            'rule_id' => $rule->id,
            'device_id' => $device->id,
            'type' => $rule->type,
            'state' => 'resolved',
            'value' => $value ? mb_substr($value, 0, 255) : null,
            'message' => mb_substr($message, 0, 500),
            'opened_at' => now(),
            'resolved_at' => now(),
        ]);
        $this->notifyOpen($event, $rule);
    }

    // ---------------------------------------------------------- evaluation --

    /** Called every minute by mgmt:alerts. */
    public function evaluate(): array
    {
        $stats = ['opened' => 0, 'resolved' => 0, 'mailed' => 0];
        $rules = MgmtAlertRule::where('enabled', true)->whereNotIn('type', self::ONE_SHOT)->get();
        if ($rules->isEmpty()) {
            return $stats + $this->flushPending();
        }

        $devices = Device::query()->approved()->get()->keyBy('id');
        $telemetry = MgmtTelemetryLatest::whereIn('device_id', $devices->keys())->get()->keyBy('device_id');

        foreach ($rules as $rule) {
            foreach ($devices as $device) {
                if (! $rule->covers($device)) {
                    continue;
                }
                [$breach, $value, $message] = $this->check($rule, $device, $telemetry->get($device->id));
                if ($breach === null) {
                    continue; // no data: leave state as is
                }
                if ($breach) {
                    if ($this->open($rule, $device, $value, $message)) {
                        $stats['opened']++;
                    }
                } elseif ($this->resolve($rule, $device, $value)) {
                    $stats['resolved']++;
                }
            }
        }

        // Rules that were deleted/disabled or devices that left scope: close quietly.
        MgmtAlertEvent::where('state', 'open')
            ->whereNotIn('rule_id', $rules->pluck('id'))
            ->update(['state' => 'resolved', 'open_key' => null, 'resolved_at' => now(), 'updated_at' => now()]);

        return $stats + $this->flushPending();
    }

    /**
     * @return array{0:?bool,1:?string,2:string} [breach (null = unknown), value, message]
     */
    private function check(MgmtAlertRule $rule, Device $device, ?MgmtTelemetryLatest $t): array
    {
        switch ($rule->type) {
            case 'offline':
                $minutes = max(1, (int) $rule->param('minutes', config('mgmt.alerts.offline_minutes', 10)));
                if ($device->last_online_at === null) {
                    return [null, null, ''];
                }
                $offline = $device->last_online_at->lt(now()->subMinutes($minutes));

                return [$offline, $offline ? 'last seen '.$device->last_online_at->diffForHumans() : 'online',
                    "Offline for more than {$minutes} min (last seen ".$this->local($device->last_online_at).')'];

            case 'disk_low':
                if ($t === null || $t->disk_min_free_pct === null || $t->isStale()) {
                    return [null, null, ''];
                }
                $pct = (float) $rule->param('free_pct', config('mgmt.alerts.disk_free_pct', 10));
                $worst = collect($t->data['disks'] ?? [])->filter(fn ($d) => ($d['total'] ?? 0) > 0)
                    ->sortBy(fn ($d) => $d['free'] / $d['total'])->first();
                $label = $worst ? ($worst['mount'].' '.round($worst['free'] / $worst['total'] * 100, 1).'% free') : '';
                // Hysteresis: clear 2 points above the threshold.
                $open = $this->isOpen($rule, $device);
                $breach = $open ? $t->disk_min_free_pct < $pct + 2 : $t->disk_min_free_pct < $pct;

                return [$breach, $label, "Free disk space below {$pct}%: {$label}"];

            case 'cpu_high':
            case 'mem_high':
                if ($t === null || $t->isStale()) {
                    return [null, null, ''];
                }
                $isCpu = $rule->type === 'cpu_high';
                $value = $isCpu ? $t->cpu_pct : $t->memPct();
                if ($value === null) {
                    return [null, null, ''];
                }
                $limit = (float) $rule->param('pct', config($isCpu ? 'mgmt.alerts.cpu_pct' : 'mgmt.alerts.mem_pct', 90));
                $minutes = max(1, (int) $rule->param('minutes', config('mgmt.alerts.sustained_minutes', 15)));
                $state = MgmtAlertState::firstOrCreate(['rule_id' => $rule->id, 'device_id' => $device->id]);
                if ($value >= $limit) {
                    if ($state->breach_since === null) {
                        $state->update(['breach_since' => now()]);
                    }
                    $sustained = $state->breach_since->lte(now()->subMinutes($minutes));

                    return [$sustained ? true : ($this->isOpen($rule, $device) ? true : null), round($value, 1).'%',
                        ($isCpu ? 'CPU' : 'Memory')." at or above {$limit}% for {$minutes} min (now ".round($value, 1).'%)'];
                }
                if ($state->breach_since !== null) {
                    $state->update(['breach_since' => null]);
                }

                return [false, round($value, 1).'%', ''];

            case 'reboot_required':
                if ($t === null || $t->isStale()) {
                    return [null, null, ''];
                }

                return [(bool) $t->pending_reboot, $t->pending_reboot ? 'pending' : 'no', 'A reboot is pending'];

            case 'service_stopped':
                return $this->checkServices($rule, $device);

            case 'event_log_match':
                return $this->checkEventLog($rule, $device);
        }

        return [null, null, ''];
    }

    /** Watched services: evaluated from the latest svc.list result (refreshed by system jobs). */
    private function checkServices(MgmtAlertRule $rule, Device $device): array
    {
        $watch = array_values(array_filter(array_map('trim', (array) $rule->param('services', []))));
        if ($watch === []) {
            return [null, null, ''];
        }
        $job = MgmtJob::where('device_id', $device->id)->where('action', 'svc.list')
            ->where('state', 'succeeded')->where('finished_at', '>', now()->subMinutes(30))->latest('id')->first();
        $this->ensureSystemJob($device, 'svc.list', [], 10);
        if ($job === null) {
            return [null, null, ''];
        }
        $services = collect($job->result['services'] ?? [])->keyBy(fn ($s) => strtolower((string) ($s['name'] ?? '')));
        $stopped = [];
        foreach ($watch as $name) {
            $s = $services->get(strtolower($name));
            if ($s !== null && ! in_array(strtolower((string) ($s['state'] ?? '')), ['running', 'active'], true)) {
                $stopped[] = $name;
            }
        }

        return [$stopped !== [], $stopped ? implode(', ', $stopped) : 'running', 'Watched service(s) not running: '.implode(', ', $stopped)];
    }

    /** Event-log match: periodic logs.query, then a case-insensitive substring match. */
    private function checkEventLog(MgmtAlertRule $rule, Device $device): array
    {
        $needle = trim((string) $rule->param('match', ''));
        if ($needle === '') {
            return [null, null, ''];
        }
        $params = array_filter([
            'source' => (string) $rule->param('source', $device->platform() === 'windows' ? 'system' : ($device->platform() === 'macos' ? 'unified' : 'journal')),
            'level' => $rule->param('level') ?: null,
            'since_minutes' => 30,
            'limit' => 200,
        ]);
        $job = MgmtJob::where('device_id', $device->id)->where('action', 'logs.query')->where('state', 'succeeded')
            ->where('issuer_name', 'system')->where('finished_at', '>', now()->subMinutes(30))->latest('id')->first();
        $this->ensureSystemJob($device, 'logs.query', $params, 15);
        if ($job === null) {
            return [null, null, ''];
        }
        $hits = collect($job->result['entries'] ?? [])->filter(fn ($e) => is_array($e)
            && str_contains(mb_strtolower((string) ($e['message'] ?? '')), mb_strtolower($needle)));

        return [$hits->isNotEmpty(), $hits->count().' match(es)',
            "Event log matched \"{$needle}\": ".mb_substr((string) ($hits->first()['message'] ?? ''), 0, 200)];
    }

    /** Queue a system info job when the last one is older than $minutes and none is pending. */
    private function ensureSystemJob(Device $device, string $action, array $params, int $minutes): void
    {
        if (! $device->isOnline() || ! TokenService::hasActiveToken($device)) {
            return;
        }
        $recent = MgmtJob::where('device_id', $device->id)->where('action', $action)
            ->where(fn ($q) => $q->whereNotIn('state', MgmtJob::TERMINAL_STATES)->orWhere('created_at', '>', now()->subMinutes($minutes)))
            ->exists();
        if (! $recent) {
            try {
                app(JobService::class)->create($device, $action, $params, null, ['system' => true]);
            } catch (InvalidParams) {
                // signing key missing / management paused: nothing to do
            }
        }
    }

    private function isOpen(MgmtAlertRule $rule, Device $device): bool
    {
        return MgmtAlertEvent::where('open_key', $rule->id.':'.$device->id)->exists();
    }

    private function open(MgmtAlertRule $rule, Device $device, ?string $value, string $message): bool
    {
        try {
            $event = MgmtAlertEvent::create([
                'rule_id' => $rule->id,
                'device_id' => $device->id,
                'type' => $rule->type,
                'state' => 'open',
                'open_key' => $rule->id.':'.$device->id,
                'value' => $value ? mb_substr($value, 0, 255) : null,
                'message' => mb_substr($message, 0, 500),
                'opened_at' => now(),
            ]);
        } catch (QueryException) {
            // Already open: de-duplicated by the unique open_key.
            MgmtAlertEvent::where('open_key', $rule->id.':'.$device->id)->update(['value' => $value ? mb_substr($value, 0, 255) : null]);

            return false;
        }
        $this->notifyOpen($event, $rule);

        return true;
    }

    private function resolve(MgmtAlertRule $rule, Device $device, ?string $value): bool
    {
        $event = MgmtAlertEvent::where('open_key', $rule->id.':'.$device->id)->first();
        if ($event === null) {
            return false;
        }
        $event->update(['state' => 'resolved', 'open_key' => null, 'resolved_at' => now()]);
        if ($rule->notify_recovery && $event->notified_at !== null && ! $rule->digest && ! $this->snoozed($event)) {
            $this->mail($rule, new AlertMail($event, $rule, true)) && $event->update(['recovery_notified_at' => now()]);
        }

        return true;
    }

    // -------------------------------------------------------- notification --

    private function notifyOpen(MgmtAlertEvent $event, MgmtAlertRule $rule): void
    {
        if ($rule->digest || $this->snoozed($event)) {
            return;
        }
        if ($this->inQuietHours($rule)) {
            $event->update(['notify_pending' => true]);

            return;
        }
        if ($this->mail($rule, new AlertMail($event, $rule, false))) {
            $event->update(['notified_at' => now(), 'notify_pending' => false]);
        }
    }

    /** Send emails deferred by quiet hours once the window has passed. */
    private function flushPending(): array
    {
        $mailed = 0;
        MgmtAlertEvent::where('notify_pending', true)->with('rule')->get()->each(function (MgmtAlertEvent $e) use (&$mailed) {
            if ($e->rule === null || $this->inQuietHours($e->rule)) {
                return;
            }
            if ($e->state === 'resolved' && ! in_array($e->type, self::ONE_SHOT, true)) {
                $e->update(['notify_pending' => false]); // cleared during the night: nothing to say

                return;
            }
            if ($this->snoozed($e) || $this->mail($e->rule, new AlertMail($e, $e->rule, false))) {
                $e->update(['notify_pending' => false, 'notified_at' => $this->snoozed($e) ? null : now()]);
                $mailed++;
            }
        });

        return ['mailed' => $mailed];
    }

    /** Daily digest per digest rule: everything opened since the last digest. */
    public function sendDigests(): int
    {
        $sent = 0;
        MgmtAlertRule::where('enabled', true)->where('digest', true)->get()->each(function (MgmtAlertRule $rule) use (&$sent) {
            $events = MgmtAlertEvent::where('rule_id', $rule->id)->whereNull('digest_sent_at')
                ->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<', now()))
                ->with('device')->orderBy('opened_at')->limit(500)->get();
            if ($events->isEmpty()) {
                return;
            }
            if ($this->mail($rule, new AlertDigestMail($rule, $events))) {
                MgmtAlertEvent::whereIn('id', $events->pluck('id'))->update(['digest_sent_at' => now()]);
                $sent++;
            }
        });

        return $sent;
    }

    private function snoozed(MgmtAlertEvent $event): bool
    {
        return $event->snoozed_until !== null && $event->snoozed_until->isFuture();
    }

    public function inQuietHours(MgmtAlertRule $rule, ?Carbon $at = null): bool
    {
        if (! $rule->quiet_start || ! $rule->quiet_end) {
            return false;
        }
        $now = ($at ?? now())->copy()->setTimezone((string) config('mgmt.alerts.timezone', 'Australia/Melbourne'))->format('H:i');
        $s = $rule->quiet_start;
        $e = $rule->quiet_end;

        return $s <= $e ? ($now >= $s && $now < $e) : ($now >= $s || $now < $e);
    }

    /** Send to the rule's recipients (default: every active super-admin with an email). */
    /** Logged at most once per process: mgmt:tick is one process per minute, so once per tick. */
    /**
     * Can alert mail go out at all? Settings → Outbound Email (SMTP) enabled, or the opt-in
     * MGMT_MAIL_ENV_FALLBACK (off by default since 2fde704: alerts only via CortenDesk mail).
     */
    public function mailDeliveryOn(): bool
    {
        return app(MailSettings::class)->isEnabled() || (bool) config('mgmt.mail.use_env_mailer_when_smtp_off', false);
    }

    public function mail(MgmtAlertRule $rule, Mailable $mail): bool
    {
        if (! $this->mailDeliveryOn()) {
            // Once a day, not once per scheduler run (alerts:evaluate runs every minute).
            if (Cache::add('mgmt:alerts:mail_off_warned', true, now()->addDay())) {
                Log::warning('GIA RD alerts: email delivery is off (Settings → Outbound Email (SMTP) disabled); alerts are recorded but not mailed.');
            }

            return false;
        }

        $to = $rule->recipientList();
        if ($to === []) {
            $to = User::where('is_admin', true)->where('is_active', true)->whereNotNull('email')->pluck('email')
                ->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))->values()->all();
        }
        if ($to === []) {
            return false;
        }

        $settings = app(MailSettings::class);
        $ok = true;
        foreach ($to as $address) {
            if ($settings->isEnabled()) {
                $ok = $settings->send(clone $mail, $address) && $ok;
            } elseif (config('mgmt.mail.use_env_mailer_when_smtp_off', true)) {
                try {
                    Mail::to($address)->send(clone $mail);
                } catch (\Throwable $e) {
                    Log::warning('mgmt alert mail failed: '.$e->getMessage());
                    $ok = false;
                }
            } else {
                $ok = false;
            }
        }

        return $ok;
    }

    /** @return Collection<int,MgmtAlertRule> */
    private function rulesFor(string $type, Device $device): Collection
    {
        return MgmtAlertRule::where('enabled', true)->where('type', $type)->get()->filter(fn ($r) => $r->covers($device));
    }

    public function local(?\DateTimeInterface $t): string
    {
        return $t ? Carbon::instance($t)->setTimezone((string) config('mgmt.alerts.timezone', 'Australia/Melbourne'))->format('D j M Y H:i T') : '';
    }

    /** Acknowledge / snooze from the console. */
    public function acknowledge(MgmtAlertEvent $event, User $by): void
    {
        $event->update(['acknowledged_by' => $by->id, 'acknowledged_at' => now()]);
    }

    public function snooze(MgmtAlertEvent $event, int $minutes): void
    {
        $event->update(['snoozed_until' => now()->addMinutes(max(1, min(60 * 24 * 30, $minutes)))]);
    }

    public static function fromAddress(): array
    {
        $address = trim((string) config('mgmt.mail.from_address'));
        if ($address === '') {
            $address = app(MailSettings::class)->fromAddress() ?: (string) config('mail.from.address');
        }

        return [$address, (string) config('mgmt.mail.from_name', 'GIA RD')];
    }
}
