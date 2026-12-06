<?php

// Modified by GIA Consulting: GIA RD remote management agent API (docs/gia/mgmt-protocol.md §3-§6).

namespace App\Http\Controllers\Mgmt;

use App\Http\Controllers\Controller;
use App\Models\ConsoleAudit;
use App\Models\MgmtFile;
use App\Models\MgmtJob;
use App\Models\MgmtPackage;
use App\Services\Mgmt\AlertService;
use App\Services\Mgmt\FileStore;
use App\Services\Mgmt\JobService;
use App\Services\Mgmt\TelemetryService;
use App\Services\Mgmt\TokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Endpoints the GIA RD agent calls, under /api/mgmt. Errors are JSON
 * {"error": "..."}; a bad or missing bearer is 401 (spec §3).
 */
class AgentApiController extends Controller
{
    public function __construct(private TokenService $tokens, private JobService $jobs) {}

    /** POST /api/mgmt/enroll (no bearer, spec §4 + §9 nonce). */
    public function enroll(Request $request): JsonResponse
    {
        if ($off = $this->disabled()) {
            return $off;
        }
        $result = $this->tokens->enroll(
            self::str($request, 'id'),
            self::str($request, 'uuid'),
            is_string($request->input('nonce')) ? $request->input('nonce') : null,
            [
                'agent_version' => self::str($request, 'agent_version'),
                'os' => self::str($request, 'os'),
                'arch' => self::str($request, 'arch'),
            ],
            (string) $request->ip(),
        );

        return response()->json($result['body'], $result['status']);
    }

    /** POST /api/mgmt/report (bearer, spec §3). */
    public function report(Request $request): JsonResponse
    {
        if ($off = $this->disabled(hard: true)) {
            return $off;
        }
        $device = $this->tokens->authenticate($request);
        if ($device === null) {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        $jobId = self::str($request, 'job_id');
        $state = self::str($request, 'state');
        if (! in_array($state, MgmtJob::REPORTABLE_STATES, true)) {
            return response()->json(['error' => 'bad_state'], 422);
        }

        $job = preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $jobId) ? MgmtJob::where('ulid', $jobId)->first() : null;
        if ($job === null || $job->device_id !== $device->id) {
            if ($state === 'rejected') {
                // A forged or foreign job reached the agent: accepted and logged (spec §3).
                $reason = Str::limit((string) $request->input('reason', ''), 100, '');
                ConsoleAudit::system('mgmt.security', "device {$device->rustdesk_id} rejected unknown job ".Str::limit($jobId, 40, '')." ({$reason})", 'device', $device->rustdesk_id);
                app(AlertService::class)->securityEvent('admin_action', $device, "Agent rejected an unknown job ({$reason})", 'rejected_unknown_job');

                return response()->json(['ok' => true]);
            }

            return response()->json(['error' => 'unknown_job'], 404);
        }

        $applied = $this->jobs->applyReport($job, $request->only([
            'state', 'exit_code', 'reason', 'output', 'result', 'progress', 'started_at', 'finished_at',
        ]));

        // A job the console itself signed failing verification on the agent means the stored
        // payload was altered (DB write) or the signing key changed: as serious as a forged job.
        $reason = Str::limit((string) $request->input('reason', ''), 100, '');
        if ($applied && $state === 'rejected' && in_array($reason, ['bad_signature', 'wrong_device'], true)) {
            ConsoleAudit::system('mgmt.security', "device {$device->rustdesk_id} rejected console job {$job->ulid} ({$job->action}): {$reason}", 'device', $device->rustdesk_id);
            app(AlertService::class)->securityEvent('admin_action', $device, "Agent rejected a console-signed job ({$reason}): {$job->action} {$job->ulid}", 'rejected_'.$reason);
        }

        return response()->json(['ok' => true]);
    }

    /** POST /api/mgmt/telemetry (bearer, spec §5). */
    public function telemetry(Request $request, TelemetryService $telemetry): JsonResponse
    {
        if ($off = $this->disabled(hard: true)) {
            return $off;
        }
        $device = $this->tokens->authenticate($request);
        if ($device === null) {
            return response()->json(['error' => 'unauthorized'], 401);
        }
        $telemetry->ingest($device, $request->all(), (string) $request->ip());

        return response()->json(['ok' => true]);
    }

    /** GET /api/mgmt/download/{job} (bearer). One job, its own file, a few attempts. */
    public function download(Request $request, string $job): Response
    {
        if ($off = $this->disabled()) {
            return $off;
        }
        $device = $this->tokens->deviceForBearer($request);
        if ($device === null) {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        $model = MgmtJob::where('ulid', $job)->first();
        if ($model === null || $model->device_id !== $device->id || ! in_array($model->action, ['software.install', 'file.push'], true)) {
            return response()->json(['error' => 'unknown_job'], 404);
        }
        if ($model->isTerminal() || $model->expires_at === null || $model->expires_at->isPast()) {
            return response()->json(['error' => 'job_closed'], 410);
        }

        // Atomic one-time-ish authorisation: a small retry budget per job.
        $max = (int) config('mgmt.download_max_per_job', 5);
        $claimed = MgmtJob::whereKey($model->id)->where('downloads', '<', $max)->update(['downloads' => DB::raw('downloads + 1')]);
        if ($claimed === 0) {
            return response()->json(['error' => 'download_limit'], 429);
        }

        $path = null;
        $name = 'download.bin';
        if ($model->action === 'software.install') {
            $pkg = MgmtPackage::find((int) ($model->params['package_id'] ?? 0));
            $path = $pkg?->storage_path;
            $name = $pkg?->filename ?? $name;
        } else {
            $file = MgmtFile::where('job_id', $model->id)->where('direction', 'push')->first();
            $path = $file?->storage_path;
            $name = $file?->filename ?? $name;
        }

        $store = app(FileStore::class);
        if ($path === null || ! is_file($path) || ! $store->isInside($path)
            || filesize($path) !== (int) ($model->params['size'] ?? -1)) {
            return response()->json(['error' => 'file_missing'], 404);
        }

        $response = new BinaryFileResponse($path, 200, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-SHA256' => (string) ($model->params['sha256'] ?? ''),
        ], false);
        $response->setContentDisposition('attachment', FileStore::safeName($name));

        return $response;
    }

    /** POST /api/mgmt/upload/{job} (bearer): raw body of a file.pull. */
    public function upload(Request $request, string $job, FileStore $store): JsonResponse
    {
        if ($off = $this->disabled()) {
            return $off;
        }
        $device = $this->tokens->deviceForBearer($request);
        if ($device === null) {
            return response()->json(['error' => 'unauthorized'], 401);
        }
        $model = MgmtJob::where('ulid', $job)->first();
        if ($model === null || $model->device_id !== $device->id || $model->action !== 'file.pull') {
            return response()->json(['error' => 'unknown_job'], 404);
        }
        if ($model->isTerminal() || MgmtFile::where('job_id', $model->id)->where('direction', 'pull')->exists()) {
            return response()->json(['error' => 'job_closed'], 410);
        }

        $max = (int) ($model->params['max_bytes'] ?? 0);
        $dest = $store->filesRoot().'/'.Str::uuid()->toString().'.bin';
        $in = $request->getContent(true);
        $out = fopen($dest, 'xb');
        $size = 0;
        $ctx = hash_init('sha256');
        while (! feof($in)) {
            $buf = fread($in, 1024 * 1024);
            if ($buf === false || $buf === '') {
                break;
            }
            $size += strlen($buf);
            if ($size > $max) {
                fclose($out);
                @unlink($dest);

                return response()->json(['error' => 'too_large'], 413);
            }
            hash_update($ctx, $buf);
            fwrite($out, $buf);
        }
        fclose($out);
        @chmod($dest, 0640);
        $sha = hash_final($ctx);

        MgmtFile::create([
            'direction' => 'pull',
            'job_id' => $model->id,
            'device_id' => $device->id,
            'filename' => FileStore::safeName((string) ($model->params['path'] ?? 'file')),
            'remote_path' => mb_substr((string) ($model->params['path'] ?? ''), 0, 1024),
            'size' => $size,
            'sha256' => $sha,
            'storage_path' => $dest,
        ]);

        return response()->json(['ok' => true, 'size' => $size, 'sha256' => $sha]);
    }

    /**
     * hard = only the config kill switch. Reports and telemetry keep flowing
     * while an administrator has paused job delivery from the console, so
     * jobs already running still land their outcome.
     */
    private function disabled(bool $hard = false): ?JsonResponse
    {
        $on = $hard ? (bool) config('mgmt.enabled', true) : JobService::enabled();

        return $on ? null : response()->json(['error' => 'mgmt_disabled'], 503);
    }

    private static function str(Request $request, string $key): string
    {
        $v = $request->input($key, '');

        return is_scalar($v) ? mb_substr((string) $v, 0, 256) : '';
    }
}
