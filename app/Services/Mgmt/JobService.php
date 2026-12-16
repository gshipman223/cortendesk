<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md §2, §3, §9).

namespace App\Services\Mgmt;

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\MgmtJob;
use App\Models\MgmtJobBatch;
use App\Models\MgmtJobReport;
use App\Models\MgmtSetting;
use App\Models\MgmtTelemetryLatest;
use App\Models\User;
use App\Services\Mgmt\LocalAccounts\LocalAccountVault;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Job creation, signing, delivery and the report state machine.
 *
 *   queued ──heartbeat──▶ sent ──report──▶ received ▶ running|downloading ▶ verifying ▶ installing
 *      │                    │                                        └──▶ succeeded | failed | timed_out
 *      │                    └─ no report by expires_at+skew ─▶ timed_out (reason no_report)      | rejected | reboot_required
 *      └─ not delivered by expires_at ─▶ expired (console only)
 *      └─ operator cancel ─▶ cancelled (console only, never after delivery)
 *
 * A job is re-sent in every heartbeat until any report arrives or it expires
 * (spec §3). Terminal states are final, except that a real agent report may
 * replace the console's own `timed_out/no_report` guess.
 */
class JobService
{
    public function __construct(private Signer $signer) {}

    public static function enabled(): bool
    {
        return (bool) config('mgmt.enabled', true) && MgmtSetting::get('paused_all', '0') !== '1';
    }

    /**
     * Create (and sign) one job. Permission and device visibility are the
     * caller's job (Livewire components); this enforces everything else.
     *
     * @param  array<string,mixed>  $params
     * @param  array{batch?:MgmtJobBatch,ttl?:int,hold?:bool,canary?:bool,system?:bool}  $opt
     */
    public function create(Device $device, string $action, array $params, ?User $issuer, array $opt = []): MgmtJob
    {
        if (! self::enabled()) {
            throw new InvalidParams(__('mgmt.mgmt_disabled'));
        }
        if ($device->trashed() || $device->status !== Device::STATUS_ACTIVE) {
            throw new InvalidParams(__('mgmt.device_not_active'));
        }
        if ((string) $device->uuid === '') {
            throw new InvalidParams(__('mgmt.device_no_uuid'));
        }
        if (! $this->signer->isConfigured()) {
            throw new InvalidParams(__('mgmt.no_signing_key'));
        }

        $ulid = (string) Str::ulid();

        if (in_array($action, ['power.restart', 'power.shutdown'], true) && ! array_key_exists('delay', $params)) {
            $params['delay'] = self::defaultPowerDelay($device);
        }
        if (in_array($action, Actions::DOWNLOADS, true)) {
            $params['url_path'] = Actions::urlPath($ulid);
        }

        $params = Actions::validate($action, $params);
        $ttl = (int) ($opt['ttl'] ?? Actions::ttl($action));

        $job = new MgmtJob([
            'ulid' => $ulid,
            'device_id' => $device->id,
            'batch_id' => isset($opt['batch']) ? $opt['batch']->id : null,
            'action' => $action,
            'params' => $params,
            'params_hash' => hash('sha256', self::encodeParams($params)),
            'state' => MgmtJob::QUEUED,
            'issuer_id' => $issuer?->id,
            'issuer_name' => $issuer ? self::issuerName($issuer) : 'system',
            'ttl_seconds' => $ttl,
            'canary' => (bool) ($opt['canary'] ?? false),
        ]);

        if (! empty($opt['hold'])) {
            // Held (canary rollout / schedule): signed when released.
            $job->not_before = Carbon::create(2999, 1, 1);
        } else {
            $this->sign($job, $device, (string) $device->uuid, now());
        }

        $job->save();

        $summary = "{$action} on {$device->rustdesk_id}".($job->batch_id ? " (batch {$opt['batch']->ulid})" : '');
        if (empty($opt['system'])) {
            ConsoleAudit::record('mgmt.job.create', $summary.' job '.$ulid, 'device', $device->rustdesk_id);
        } else {
            ConsoleAudit::system('mgmt.job.create', $summary.' job '.$ulid, 'device', $device->rustdesk_id);
        }

        if (in_array($action, ['agent.pause', 'power.restart', 'power.shutdown', 'session.logoff', 'script.run', 'software.uninstall', 'pkgmgr.uninstall', 'file.pull', 'file.push'], true)) {
            app(AlertService::class)->securityEvent('admin_action', $device, "{$action} issued by ".($job->issuer_name ?? 'system'), $action);
        }

        return $job;
    }

    /**
     * One job per device under a batch. Devices that fail validation are
     * skipped and reported back, never silently dropped.
     *
     * @param  iterable<Device>  $devices
     * @return array{batch:MgmtJobBatch,created:int,skipped:array<string,string>}
     */
    public function createBatch(iterable $devices, string $action, array $params, ?User $issuer, string $label, string $target, int $canary = 0, ?\Closure $paramsFor = null): array
    {
        $devices = collect($devices)->values();
        $batch = MgmtJobBatch::create([
            'ulid' => (string) Str::ulid(),
            'action' => $action,
            'params' => $params,
            'label' => Str::limit($label, 250),
            'target' => Str::limit($target, 250),
            'issuer_id' => $issuer?->id,
            'issuer_name' => $issuer ? self::issuerName($issuer) : 'system',
            'device_count' => $devices->count(),
            'canary_count' => $canary > 0 ? min($canary, $devices->count()) : 0,
            'canary_state' => $canary > 0 && $devices->count() > $canary ? 'pending' : null,
        ]);

        $created = 0;
        $skipped = [];
        foreach ($devices as $i => $device) {
            $isCanary = $batch->canary_state !== null && $i < $batch->canary_count;
            $hold = $batch->canary_state !== null && ! $isCanary;
            try {
                $p = $paramsFor ? $paramsFor($device) : $params;
                $this->create($device, $action, $p, $issuer, ['batch' => $batch, 'hold' => $hold, 'canary' => $isCanary]);
                $created++;
            } catch (InvalidParams $e) {
                $skipped[$device->rustdesk_id] = $e->getMessage();
            }
        }

        ConsoleAudit::record('mgmt.batch.create', "{$action} batch {$batch->ulid}: {$created} device(s), target {$target}", 'mgmt_batch', $batch->ulid);

        return ['batch' => $batch, 'created' => $created, 'skipped' => $skipped];
    }

    /** Release a held job: stamp a fresh issue/expiry window and sign it. */
    public function release(MgmtJob $job): void
    {
        $device = $job->device;
        if ($job->state !== MgmtJob::QUEUED || $device === null || $device->trashed()) {
            return;
        }
        $this->sign($job, $device, (string) $device->uuid, now());
        $job->not_before = null;
        $job->save();
    }

    /** Operator cancel: only before the job has ever been delivered. */
    public function cancel(MgmtJob $job): bool
    {
        $n = MgmtJob::whereKey($job->id)->where('state', MgmtJob::QUEUED)
            ->update(['state' => 'cancelled', 'finished_at' => now(), 'reason' => 'cancelled', 'updated_at' => now()]);
        if ($n > 0) {
            ConsoleAudit::record('mgmt.job.cancel', "cancelled {$job->action} job {$job->ulid}", 'device', $job->device?->rustdesk_id);
            app(LocalAccountVault::class)->sweep();
        }

        return $n > 0;
    }

    /**
     * Envelopes for the heartbeat reply (spec §2): oldest first, at most 10,
     * not expired, never reported. Marks them `sent`.
     *
     * @return array<int,array{kid:string,payload:string,sig:string}>
     */
    public function deliverFor(Device $device, string $sentUuid): array
    {
        if (! self::enabled() || ! $this->signer->isConfigured()) {
            return [];
        }

        $now = now();
        $this->expireFor($device->id);

        $jobs = MgmtJob::where('device_id', $device->id)
            ->whereIn('state', [MgmtJob::QUEUED, MgmtJob::SENT])
            ->whereNotNull('payload')
            ->where(fn ($q) => $q->whereNull('not_before')->orWhere('not_before', '<=', $now))
            ->where('expires_at', '>', $now)
            ->orderBy('id')
            ->limit((int) config('mgmt.heartbeat.max_jobs', 10))
            ->get();

        $out = [];
        foreach ($jobs as $job) {
            // The payload must carry the uuid exactly as this client sends it.
            $payload = json_decode((string) base64_decode((string) $job->payload), true);
            if (($payload['device_uuid'] ?? null) !== $sentUuid || ($payload['device_id'] ?? null) !== $device->rustdesk_id
                || $job->kid !== $this->signer->kid()) {
                $this->sign($job, $device, $sentUuid, $job->issued_at ?? $now, keepWindow: true);
            }

            $update = ['deliveries' => DB::raw('deliveries + 1'), 'updated_at' => $now];
            if ($job->state === MgmtJob::QUEUED) {
                $update['state'] = MgmtJob::SENT;
                $update['sent_at'] = $now;
            }
            // Guard on state: a report may have landed since the select.
            MgmtJob::whereKey($job->id)->whereIn('state', [MgmtJob::QUEUED, MgmtJob::SENT])->update($update + [
                'payload' => $job->payload, 'sig' => $job->sig, 'kid' => $job->kid,
            ]);

            // Password resets ship a sealed envelope built in memory. The row
            // keeps the placeholder payload, so a stored job never holds the secret.
            $wire = app(LocalAccountVault::class)->wireEnvelope($job, $device, $sentUuid);
            if ($wire === false) {
                continue;
            }
            $out[] = $wire ?? ['kid' => $job->kid, 'payload' => $job->payload, 'sig' => $job->sig];
        }

        return $out;
    }

    /**
     * Apply an agent report (spec §3 + §9 precedence). Returns false when the
     * report was ignored (already terminal / duplicate terminal).
     *
     * @param  array<string,mixed>  $r
     */
    public function applyReport(MgmtJob $job, array $r): bool
    {
        $r = app(LocalAccountVault::class)->scrubReport($job, $r);
        $state = (string) $r['state'];
        $exit = isset($r['exit_code']) && is_numeric($r['exit_code']) ? (int) $r['exit_code'] : null;

        // Installers' "success, reboot needed" codes (spec §3).
        if (in_array($exit, [3010, 1641], true) && in_array($state, ['succeeded', 'failed'], true)) {
            $state = 'reboot_required';
        }

        return DB::transaction(function () use ($job, $r, $state, $exit) {
            /** @var MgmtJob $job */
            $job = MgmtJob::whereKey($job->id)->lockForUpdate()->first();
            $terminalNow = MgmtJob::isTerminalState($state);

            if ($job->isTerminal()) {
                // Console-inferred timeouts yield to the agent's real outcome.
                $replaceable = $job->state === 'timed_out' && $job->reason === 'no_report' && $terminalNow;
                if (! $replaceable) {
                    return false;
                }
            }

            try {
                MgmtJobReport::create(['job_id' => $job->id, 'state' => $state, 'exit_code' => $exit, 'reason' => $this->reasonOf($r)]);
            } catch (QueryException) {
                // Duplicate (job, state): idempotent for terminal reports; a
                // repeated non-terminal state still refreshes progress (§9).
                if ($terminalNow) {
                    return false;
                }
            }

            $now = now();
            $job->state = $state;
            $job->last_report_at = $now;
            $job->received_at ??= $now;
            if (in_array($state, ['running', 'downloading', 'verifying', 'installing'], true) || $terminalNow) {
                $job->started_at ??= isset($r['started_at']) && is_numeric($r['started_at'])
                    ? Carbon::createFromTimestamp((int) $r['started_at']) : $now;
            }
            if ($terminalNow) {
                $job->finished_at = isset($r['finished_at']) && is_numeric($r['finished_at'])
                    ? Carbon::createFromTimestamp((int) $r['finished_at']) : $now;
            }
            // Agent timestamps come from the device clock, which may lag the console's. Never show a
            // job starting before it was created or finishing before it started.
            $floor = $job->created_at;
            if ($job->started_at !== null && $floor !== null && $job->started_at->lt($floor)) {
                $job->started_at = $floor->copy();
            }
            $floor = $job->started_at ?? $floor;
            if ($job->finished_at !== null && $floor !== null && $job->finished_at->lt($floor)) {
                $job->finished_at = $floor->copy();
            }
            if ($exit !== null) {
                $job->exit_code = $exit;
            }
            if (($reason = $this->reasonOf($r)) !== null) {
                $job->reason = $reason;
            } elseif ($terminalNow) {
                $job->reason = null;
            }
            if (isset($r['output']) && is_string($r['output'])) {
                $job->output = self::clampOutput($r['output']);
            }
            if (isset($r['result']) && is_array($r['result'])) {
                $encoded = json_encode($r['result']);
                $job->result = ($encoded !== false && strlen($encoded) <= 4 * 1024 * 1024) ? $r['result'] : ['truncated' => true];
            }
            if (array_key_exists('progress', $r)) {
                $job->progress = is_array($r['progress']) ? array_intersect_key($r['progress'], ['done' => 1, 'total' => 1]) : null;
            }
            $job->save();

            // agent.pause: reflect the new state at once instead of waiting for the next telemetry.
            if ($job->action === 'agent.pause' && $state === 'succeeded') {
                $paused = (bool) ($job->result['paused'] ?? $job->params['paused'] ?? false)
                    || (bool) ($job->result['local_pause'] ?? false);
                MgmtTelemetryLatest::where('device_id', $job->device_id)->update(['mgmt_paused' => $paused]);
            }

            if ($terminalNow) {
                app(LocalAccountVault::class)->completeJob((int) $job->id);
                DB::afterCommit(fn () => app(AlertService::class)->jobFinished($job));
                if ($job->batch_id) {
                    DB::afterCommit(fn () => $this->advanceCanary($job->batch_id));
                }
            }

            return true;
        });
    }

    /** Canary rollout: release the rest once every canary succeeded; stop on any failure. */
    public function advanceCanary(int $batchId): void
    {
        $batch = MgmtJobBatch::find($batchId);
        if ($batch === null || $batch->canary_state !== 'pending') {
            return;
        }
        $canaries = MgmtJob::where('batch_id', $batchId)->where('canary', true)->get();
        if ($canaries->contains(fn (MgmtJob $j) => $j->isTerminal() && ! $j->isSuccess())) {
            $batch->update(['canary_state' => 'failed']);
            MgmtJob::where('batch_id', $batchId)->where('canary', false)->where('state', MgmtJob::QUEUED)
                ->update(['state' => 'cancelled', 'reason' => 'canary_failed', 'finished_at' => now(), 'updated_at' => now()]);

            return;
        }
        if ($canaries->every(fn (MgmtJob $j) => $j->isSuccess())) {
            $batch->update(['canary_state' => 'passed']);
            MgmtJob::where('batch_id', $batchId)->where('canary', false)->where('state', MgmtJob::QUEUED)
                ->whereNull('payload')->get()->each(fn (MgmtJob $j) => $this->release($j));
        }
    }

    /** Expire / time out stale jobs (scheduler, and before each delivery). */
    public function expireFor(?int $deviceId = null): int
    {
        $now = now();
        $scope = fn ($q) => $deviceId ? $q->where('device_id', $deviceId) : $q;

        $n = $scope(MgmtJob::query())->where('state', MgmtJob::QUEUED)->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->update(['state' => 'expired', 'reason' => 'expired', 'finished_at' => $now, 'updated_at' => $now]);

        // Delivered, never acknowledged: the agent would refuse it now anyway.
        $n += $scope(MgmtJob::query())->where('state', MgmtJob::SENT)
            ->where('expires_at', '<=', $now->copy()->subSeconds(300))
            ->update(['state' => 'timed_out', 'reason' => 'no_report', 'finished_at' => $now, 'updated_at' => $now]);

        // Acknowledged but silent long after its window.
        $n += $scope(MgmtJob::query())->whereIn('state', MgmtJob::PROGRESS_STATES)
            ->where('expires_at', '<=', $now->copy()->subSeconds((int) config('mgmt.report_grace_seconds', 86400)))
            ->update(['state' => 'timed_out', 'reason' => 'no_report', 'finished_at' => $now, 'updated_at' => $now]);

        app(LocalAccountVault::class)->sweep();

        return $n;
    }

    public function prune(): int
    {
        $days = (int) config('mgmt.job_retention_days', 90);
        if ($days <= 0) {
            return 0;
        }

        return MgmtJob::where('created_at', '<', now()->subDays($days))
            ->whereIn('state', MgmtJob::TERMINAL_STATES)->delete();
    }

    /** Spec §6: 60 s when a user is logged in (per latest telemetry), else 0. */
    public static function defaultPowerDelay(Device $device): int
    {
        $t = MgmtTelemetryLatest::where('device_id', $device->id)->first();

        return ($t && ! empty($t->data['users'])) ? 60 : 0;
    }

    /** Params as signed: an empty set is `{}`, never `[]`. */
    public static function encodeParams(array $params): string
    {
        return (string) json_encode($params === [] ? new \stdClass : $params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function issuerName(User $user): string
    {
        return Str::limit((string) $user->username, 100, '');
    }

    public static function clampOutput(string $output): string
    {
        $output = mb_convert_encoding($output, 'UTF-8', 'UTF-8');

        return strlen($output) > 65536 ? mb_strcut($output, -65536) : $output;
    }

    /** @param iterable<MgmtJob> $jobs */
    public static function latestPerAction(iterable $jobs): Collection
    {
        return collect($jobs)->groupBy('action')->map->first();
    }

    private function reasonOf(array $r): ?string
    {
        return isset($r['reason']) && is_string($r['reason']) && $r['reason'] !== '' ? Str::limit($r['reason'], 250, '') : null;
    }

    /** Build the payload bytes (spec §2) and sign them onto the model (not saved). */
    private function sign(MgmtJob $job, Device $device, string $uuid, \DateTimeInterface $issuedAt, bool $keepWindow = false): void
    {
        $issued = Carbon::instance($issuedAt);
        $expires = $keepWindow && $job->expires_at ? $job->expires_at : $issued->copy()->addSeconds($job->ttl_seconds);

        $payload = [
            'v' => 1,
            'job_id' => $job->ulid,
            'device_id' => (string) $device->rustdesk_id,
            'device_uuid' => $uuid,
            'action' => $job->action,
            'params' => ($job->params ?? []) === [] ? new \stdClass : $job->params,
            'issued_at' => $issued->getTimestamp(),
            'expires_at' => $expires->getTimestamp(),
            'issuer' => (string) ($job->issuer_name ?? 'system'),
        ];
        $bytes = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $env = $this->signer->envelope($bytes);

        $job->issued_at = $issued;
        $job->expires_at = $expires;
        $job->payload = $env['payload'];
        $job->sig = $env['sig'];
        $job->kid = $env['kid'];
    }
}
