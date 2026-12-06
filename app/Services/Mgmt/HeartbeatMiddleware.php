<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md §2).

namespace App\Services\Mgmt;

use App\Models\Device;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds the `gia_mgmt` key to the POST /api/heartbeat reply WITHOUT touching
 * SyncController. Pushed onto the `api` middleware group by
 * MgmtServiceProvider; a no-op for every other route.
 *
 * The device is re-resolved after the controller ran with the same checks it
 * makes (exists, not recycled, uuid pinned with the identical rule) plus
 * approved and a non-empty uuid. The response is left untouched — same
 * object, same bytes — whenever there is nothing to deliver and the device
 * already holds a token (or the enroll hint is off), and always when no
 * signing key is configured.
 */
class HeartbeatMiddleware
{
    public function __construct(private JobService $jobs, private Signer $signer) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('POST') || $request->path() !== 'api/heartbeat') {
            return $response;
        }

        try {
            return $this->inject($request, $response);
        } catch (\Throwable $e) {
            // Never let management break the stock heartbeat.
            report($e);

            return $response;
        }
    }

    private function inject(Request $request, Response $response): Response
    {
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200 || ! JobService::enabled()) {
            return $response;
        }

        $id = (string) $request->input('id', '');
        $uuid = (string) $request->input('uuid', '');
        if ($id === '' || $uuid === '') {
            return $response;
        }

        $device = Device::withTrashed()->where('rustdesk_id', $id)->first();
        if ($device === null || $device->trashed() || $device->status !== Device::STATUS_ACTIVE
            || ! DeviceIdentity::strictMatch($device->uuid, $uuid)) {
            return $response;
        }

        // No signing key = management cannot deliver anything, so there is
        // nothing to enrol for: the reply stays stock (also keeps upstream's
        // heartbeat tests, which run without a key, byte-identical).
        if (! $this->signer->isConfigured()) {
            return $response;
        }
        $enroll = ! TokenService::hasActiveToken($device) && (bool) config('mgmt.heartbeat.enroll_hint', true);
        $jobs = $this->jobs->deliverFor($device, $uuid);

        if ($jobs === [] && ! $enroll) {
            return $response;
        }

        $data = $response->getData();
        if (! is_object($data)) {
            return $response;
        }

        $mgmt = ['v' => 1, 'jobs' => $jobs];
        if ($enroll) {
            $mgmt['enroll'] = 1;
        }
        $data->gia_mgmt = $mgmt;
        $response->setData($data);

        return $response;
    }
}
