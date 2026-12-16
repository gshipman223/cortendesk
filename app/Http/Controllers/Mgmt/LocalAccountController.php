<?php

// Modified by GIA Consulting: super-admin JSON API for local OS accounts.

namespace App\Http\Controllers\Mgmt;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Mgmt\InvalidParams;
use App\Services\Mgmt\LocalAccounts\LocalAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Operator API for the Local Accounts panel. Web middleware (session, CSRF).
 * Only users.is_admin. Not on the client-admin allowlist, so tenant users
 * are refused with 403 by GiaTenantGate before this runs; everyone else is
 * refused here.
 */
class LocalAccountController extends Controller
{
    public function refresh(Request $request, int $device, LocalAccountService $accounts): JsonResponse
    {
        $row = $this->device($device);
        try {
            $job = $accounts->refresh($request->user(), $row);
        } catch (InvalidParams $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'job' => $job->ulid]);
    }

    public function action(Request $request, int $device, LocalAccountService $accounts): JsonResponse
    {
        $row = $this->device($device);
        try {
            $input = [
                'password' => $request->input('password'),
                'password_confirmation' => $request->input('password_confirmation'),
                'must_change' => $request->boolean('must_change'),
            ];
            if ($request->exists('never_expires')) {
                $input['never_expires'] = $request->boolean('never_expires');
            }
            $job = $accounts->act($request->user(), $row, (string) $request->input('action', ''), (string) $request->input('account', ''), $input);
        } catch (InvalidParams $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'job' => $job->ulid]);
    }

    private function device(int $id): Device
    {
        $device = Device::query()->find($id);
        abort_unless($device !== null, 404);

        return $device;
    }
}
