<?php

// Modified by GIA Consulting: GIA RD remote management console endpoints (uploads, exports).

namespace App\Http\Controllers\Mgmt;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\MgmtFile;
use App\Models\MgmtJob;
use App\Models\MgmtUpload;
use App\Services\Mgmt\Access;
use App\Services\Mgmt\FileStore;
use App\Support\Csv;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ConsoleController extends Controller
{
    /** POST /mgmt/uploads — start a chunked upload. */
    public function startUpload(Request $request, FileStore $store): JsonResponse
    {
        $data = $request->validate([
            'purpose' => ['required', 'in:package,file'],
            'filename' => ['required', 'string', 'max:255'],
            'size' => ['required', 'integer', 'min:1'],
        ]);
        $this->authorizeUpload($request, $data['purpose']);

        try {
            $upload = $store->startUpload($request->user(), $data['purpose'], $data['filename'], (int) $data['size']);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['token' => $upload->token, 'chunk' => (int) config('mgmt.upload_chunk_bytes')]);
    }

    /** POST /mgmt/uploads/{token}?offset=N — append one raw chunk. */
    public function chunk(Request $request, string $token, FileStore $store): JsonResponse
    {
        $upload = MgmtUpload::where('token', $token)->where('user_id', $request->user()->id)->firstOrFail();
        $this->authorizeUpload($request, $upload->purpose);

        try {
            $upload = $store->appendChunk($upload, (int) $request->query('offset', '-1'), $request->getContent(true));
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage(), 'received' => (int) $upload->fresh()?->received], 409);
        }

        return response()->json(['received' => (int) $upload->received, 'size' => (int) $upload->size]);
    }

    /** GET /mgmt/devices/{device}/jobs.csv */
    public function exportJobs(Request $request, int $device): StreamedResponse
    {
        $user = $request->user();
        abort_unless(Access::allows($user, 'manage', 'viewer'), 403);
        $model = Device::query()->visibleTo($user)->findOrFail($device);

        return response()->streamDownload(function () use ($model) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['job_id', 'action', 'state', 'exit_code', 'reason', 'issuer', 'created_at', 'sent_at', 'finished_at', 'batch', 'output_tail']);
            MgmtJob::where('device_id', $model->id)->with('batch')->orderByDesc('id')->limit(5000)->get()
                ->each(function (MgmtJob $j) use ($out) {
                    fputcsv($out, Csv::row([
                        $j->ulid, $j->action, $j->state, $j->exit_code, $j->reason, $j->issuer_name,
                        $j->created_at?->toIso8601String(), $j->sent_at?->toIso8601String(), $j->finished_at?->toIso8601String(),
                        $j->batch?->ulid, mb_substr((string) $j->output, -2000),
                    ]));
                });
            fclose($out);
        }, 'jobs-'.$model->rustdesk_id.'-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }

    /** GET /mgmt/files/{file} — a file pulled from a device. */
    public function downloadFile(Request $request, int $file, FileStore $store): BinaryFileResponse
    {
        $user = $request->user();
        abort_unless(Access::allows($user, 'manage', 'admin'), 403);
        $model = MgmtFile::findOrFail($file);
        abort_unless($model->device_id && Access::canSeeDevice($user, (int) $model->device_id), 404);
        abort_unless(is_file($model->storage_path) && $store->isInside($model->storage_path), 404);

        return response()->download($model->storage_path, $model->filename, ['Content-Type' => 'application/octet-stream']);
    }

    private function authorizeUpload(Request $request, string $purpose): void
    {
        abort_unless($purpose === 'package'
            ? Access::allows($request->user(), 'software', 'admin')
            : Access::allows($request->user(), 'manage', 'admin'), 403);
    }
}
