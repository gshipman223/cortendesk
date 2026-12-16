<?php

// Modified by GIA Consulting: seal, deliver and wipe local-account secrets.

namespace App\Services\Mgmt\LocalAccounts;

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\MgmtJob;
use App\Models\MgmtJobReport;
use App\Models\MgmtLocalAccountOp;
use App\Models\MgmtLocalAccountSnapshot;
use App\Models\User;
use App\Services\Mgmt\Signer;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The password exists as APP_KEY ciphertext on mgmt_local_account_ops, and as
 * base64 inside the signed envelope built in memory at delivery. mgmt_jobs
 * keeps a placeholder script so a stored payload never contains the secret.
 * Re-delivery rebuilds the same bytes (Ed25519 is deterministic) until the
 * job is terminal; then the ciphertext is nulled. In-flight jobs are not wiped,
 * so a heartbeat still verifies.
 */
final class LocalAccountVault
{
    private static ?bool $ready = null;

    public function __construct(private Signer $signer) {}

    public function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('mgmt_local_account_ops');
    }

    /**
     * In-memory delivery envelope for a password reset, or null when this job
     * has no sealed secret (the caller sends the stored envelope). Returns
     * false when a secret is required but cannot be sealed: the caller must
     * not ship the placeholder script.
     *
     * @return array{kid:string,payload:string,sig:string}|null|false
     */
    public function wireEnvelope(MgmtJob $job, Device $device, string $uuid): array|null|false
    {
        if (! $this->ready()) {
            return null;
        }
        $op = MgmtLocalAccountOp::where('job_id', $job->id)->first();
        if ($op === null || $op->marker === null || $op->ciphertext === null || $op->wiped_at !== null) {
            return $op !== null && $op->marker !== null && $op->wiped_at === null ? false : null;
        }
        if ($job->issued_at === null || $job->expires_at === null) {
            return false;
        }

        try {
            $secret = Crypt::decryptString($op->ciphertext);
            $params = $job->params ?? [];
            $script = base64_decode((string) ($params['content_b64'] ?? ''), true);
            if ($secret === '' || ! is_string($script) || ! str_contains($script, $op->marker)) {
                return false;
            }
            $slot = base64_encode($secret);
            if (str_contains($slot, $op->marker) || str_contains($slot, "'")) {
                return false;
            }
            $script = str_replace($op->marker, $slot, $script);
            $params['content_b64'] = base64_encode($script);
            $params['sha256'] = hash('sha256', $script);
            $bytes = $this->payloadBytes($job, $device, $uuid, $params);
            $secret = '';

            return $this->signer->envelope($bytes);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Strip the secret from an agent report before it is stored.
     *
     * @param  array<string,mixed>  $report
     * @return array<string,mixed>
     */
    public function scrubReport(MgmtJob $job, array $report): array
    {
        if (! $this->ready()) {
            return $report;
        }
        $op = MgmtLocalAccountOp::where('job_id', $job->id)->first();
        if ($op === null) {
            return $report;
        }
        if ($op->wiped_at !== null && $op->kind === MgmtLocalAccountOp::RESET_PASSWORD) {
            return $this->blind($report);
        }
        $secret = $this->plaintext($op);
        if ($op->ciphertext !== null && $secret === null) {
            return $this->blind($report);
        }

        foreach (['output', 'reason'] as $key) {
            if (isset($report[$key]) && is_string($report[$key])) {
                $report[$key] = $this->redact($report[$key], $secret);
            }
        }
        if (isset($report['result'])) {
            $json = json_encode($report['result']);
            if (is_string($json)) {
                $decoded = json_decode($this->redact($json, $secret), true);
                $report['result'] = is_array($decoded) ? $decoded : ['redacted' => true];
            }
        }

        return $report;
    }

    /** Snapshot, audit, and wipe once a local-account job is terminal. */
    public function completeJob(int $jobId): void
    {
        if (! $this->ready()) {
            return;
        }
        try {
            $this->complete($jobId);
        } catch (\Throwable) {
            report(new \RuntimeException('local-account completion failed for job '.$jobId));
            $this->forceWipe($jobId);
        }
    }

    /** Backstop for jobs that became terminal without completeJob (cancel, expiry, crash). */
    public function sweep(): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $n = 0;
        $ids = MgmtLocalAccountOp::query()->whereNull('wiped_at')->pluck('job_id');
        foreach ($ids as $jobId) {
            $job = MgmtJob::find($jobId);
            if ($job !== null && ! $job->isTerminal()) {
                continue;
            }
            $this->completeJob((int) $jobId);
            $n++;
        }

        return $n;
    }

    public function redact(string $text, ?string $secret): string
    {
        if ($secret === null || $secret === '') {
            return $text;
        }
        $needles = array_values(array_unique(array_filter([
            $secret,
            base64_encode($secret),
            rawurlencode($secret),
        ], fn ($n) => is_string($n) && $n !== '')));

        return str_replace($needles, '[redacted]', $text);
    }

    /** A short operator-facing error. Script text and secrets never pass. */
    public static function publicError(?string $reason): string
    {
        $reason = trim((string) preg_replace('/\s+/', ' ', (string) $reason));
        if ($reason === '' || strlen($reason) > 180 || preg_match('/GIA_LA_SLOT_|Set-LocalUser|SecureString|ConvertTo-SecureString|GIA_LA_SECRET/i', $reason)) {
            return __('mgmt.la_job_failed');
        }

        return $reason;
    }

    /**
     * @param  array<string,mixed>  $params
     */
    private function payloadBytes(MgmtJob $job, Device $device, string $uuid, array $params): string
    {
        $payload = [
            'v' => 1,
            'job_id' => $job->ulid,
            'device_id' => (string) $device->rustdesk_id,
            'device_uuid' => $uuid,
            'action' => $job->action,
            'params' => $params === [] ? new \stdClass : $params,
            'issued_at' => $job->issued_at->getTimestamp(),
            'expires_at' => $job->expires_at->getTimestamp(),
            'issuer' => (string) ($job->issuer_name ?? 'system'),
        ];

        return (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function complete(int $jobId): void
    {
        $refresh = null;
        DB::transaction(function () use ($jobId, &$refresh) {
            $op = MgmtLocalAccountOp::where('job_id', $jobId)->lockForUpdate()->first();
            if ($op === null || $op->wiped_at !== null) {
                return;
            }
            $job = MgmtJob::whereKey($jobId)->first();
            if ($job !== null && ! $job->isTerminal()) {
                return;
            }
            $secret = $this->plaintext($op);
            if ($job !== null) {
                $this->scrubStored($job, $secret);
            }
            $this->applySnapshot($op, $job);
            $this->auditResult($op, $job);
            if ($job !== null && $job->isSuccess() && $op->kind !== MgmtLocalAccountOp::LIST) {
                $refresh = [$job->issuer_id, $job->device_id];
            }
            $op->ciphertext = null;
            $op->wiped_at = now();
            $op->save();
            $secret = null;
        });

        if ($refresh !== null) {
            $this->queueRefresh($refresh[0], $refresh[1]);
        }
    }

    private function scrubStored(MgmtJob $job, ?string $secret): void
    {
        if ($secret === null || $secret === '') {
            return;
        }
        $job->output = $this->redact((string) $job->output, $secret);
        $job->reason = $job->reason === null ? null : Str::limit($this->redact((string) $job->reason, $secret), 250, '');
        if (is_array($job->result)) {
            $decoded = json_decode($this->redact((string) json_encode($job->result), $secret), true);
            $job->result = is_array($decoded) ? $decoded : ['redacted' => true];
        }
        $params = $job->params ?? [];
        $encoded = json_encode($params);
        if (is_string($encoded) && ($this->redact($encoded, $secret) !== $encoded || str_contains((string) $job->payload, $secret) || str_contains((string) $job->payload, base64_encode($secret)))) {
            $params = json_decode($this->redact($encoded, $secret), true);
            if (is_array($params)) {
                $job->params = $params;
            }
            if (is_string($job->payload)) {
                $job->payload = $this->redact($job->payload, $secret);
            }
            if (is_string($job->sig)) {
                $job->sig = $this->redact($job->sig, $secret);
            }
        }
        $job->save();

        foreach (MgmtJobReport::where('job_id', $job->id)->get() as $report) {
            if (is_string($report->reason) && str_contains($report->reason, $secret)) {
                $report->reason = Str::limit($this->redact($report->reason, $secret), 250, '');
                $report->save();
            }
        }

        $rid = (string) $job->device?->rustdesk_id;
        if ($rid === '') {
            return;
        }
        foreach (ConsoleAudit::where('target_type', 'device')->where('target_id', $rid)->latest('id')->limit(30)->get() as $audit) {
            if (str_contains((string) $audit->summary, $secret) || str_contains((string) $audit->summary, base64_encode($secret))) {
                $audit->summary = Str::limit($this->redact((string) $audit->summary, $secret), 250, '');
                $audit->save();
            }
        }
    }

    private function applySnapshot(MgmtLocalAccountOp $op, ?MgmtJob $job): void
    {
        if ($op->kind !== MgmtLocalAccountOp::LIST) {
            return;
        }
        $snap = MgmtLocalAccountSnapshot::firstOrNew(['device_id' => $op->device_id]);
        if ($job !== null && $job->isSuccess()) {
            try {
                $snap->accounts = ListingParser::parse((string) $job->output);
                $snap->fetched_at = now();
                $snap->job_ulid = $job->ulid;
                $snap->error = null;
            } catch (\Throwable) {
                $snap->error = __('mgmt.la_list_unreadable');
                $snap->accounts = $snap->exists ? ($snap->accounts ?? []) : [];
            }
        } else {
            $snap->accounts = $snap->exists ? ($snap->accounts ?? []) : [];
            $snap->error = self::publicError($job?->reason);
        }
        $snap->save();
    }

    private function auditResult(MgmtLocalAccountOp $op, ?MgmtJob $job): void
    {
        $result = $job?->state ?? 'missing';
        $account = $op->account_name ?: '—';
        $device = $job?->device ?? $op->device;
        $summary = Str::limit("{$op->kind} account {$account} on ".($device->rustdesk_id ?? $op->device_id).": {$result}", 250, '');
        ConsoleAudit::create([
            'user_id' => $job?->issuer_id,
            'username' => $job?->issuer_name ?: 'system',
            'action' => 'mgmt.local_account',
            'target_type' => 'device',
            'target_id' => (string) ($device->rustdesk_id ?? ''),
            'summary' => $summary,
            'ip' => null,
        ]);
    }

    private function queueRefresh(?int $issuerId, ?int $deviceId): void
    {
        if ($issuerId === null || $deviceId === null) {
            return;
        }
        try {
            $user = User::find($issuerId);
            $device = Device::find($deviceId);
            if ($user === null || $device === null || ! $user->is_admin) {
                return;
            }
            app(LocalAccountService::class)->refresh($user, $device, internal: true);
        } catch (\Throwable) {
            report(new \RuntimeException('local-account refresh after a write failed for device '.$deviceId));
        }
    }

    private function plaintext(MgmtLocalAccountOp $op): ?string
    {
        if ($op->ciphertext === null || $op->ciphertext === '') {
            return null;
        }
        try {
            $secret = Crypt::decryptString($op->ciphertext);

            return $secret === '' ? null : $secret;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string,mixed>  $report
     * @return array<string,mixed>
     */
    private function blind(array $report): array
    {
        $output = isset($report['output']) ? trim((string) $report['output']) : '';
        $report['output'] = $output === 'GIA_LA_OK' ? 'GIA_LA_OK' : '[redacted]';
        $reason = isset($report['reason']) && is_string($report['reason']) ? $report['reason'] : '';
        $report['reason'] = preg_match('/^[A-Za-z0-9_]{1,40}$/', $reason) ? $reason : null;
        if (isset($report['result'])) {
            $report['result'] = ['redacted' => true];
        }

        return $report;
    }

    private function forceWipe(int $jobId): void
    {
        MgmtLocalAccountOp::where('job_id', $jobId)->whereNull('wiped_at')->update([
            'ciphertext' => null,
            'wiped_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
