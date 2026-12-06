<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md §4, §9).

namespace App\Services\Mgmt;

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\MgmtDeviceToken;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Trust-on-first-use device tokens. The bearer is 32 random bytes, b64url,
 * returned exactly once; only sha256(token) is stored.
 */
class TokenService
{
    /** @return array{status:int, body:array<string,string>} */
    public function enroll(string $id, string $uuid, ?string $nonce, array $meta, string $ip): array
    {
        $device = DeviceIdentity::resolve($id, $uuid);
        if ($device === null) {
            return ['status' => 403, 'body' => ['error' => 'not_allowed']];
        }

        $nonceHash = is_string($nonce) && $nonce !== '' && strlen($nonce) <= 128 ? hash('sha256', $nonce) : null;

        return DB::transaction(function () use ($device, $nonceHash, $meta, $ip) {
            // Serialise concurrent enrolments for the same device.
            Device::whereKey($device->id)->lockForUpdate()->first();

            $active = MgmtDeviceToken::where('device_id', $device->id)->active()->first();
            $rotated = false;

            if ($active !== null) {
                // §9: lost-response recovery. Same nonce, < 15 min old, never used.
                $recoverable = $nonceHash !== null && $active->nonce_hash !== null
                    && hash_equals($active->nonce_hash, $nonceHash)
                    && $active->last_used_at === null
                    && $active->created_at->gt(now()->subMinutes(15));
                if (! $recoverable) {
                    return ['status' => 409, 'body' => ['error' => 'already_enrolled']];
                }
                $active->update(['revoked_at' => now()]);
                $rotated = true;
            }

            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            MgmtDeviceToken::create([
                'device_id' => $device->id,
                'token_hash' => hash('sha256', $token),
                'nonce_hash' => $nonceHash,
                'agent_version' => mb_substr((string) ($meta['agent_version'] ?? ''), 0, 64) ?: null,
                'os' => mb_substr((string) ($meta['os'] ?? ''), 0, 32) ?: null,
                'arch' => mb_substr((string) ($meta['arch'] ?? ''), 0, 32) ?: null,
                'enrolled_ip' => mb_substr($ip, 0, 64),
            ]);

            $what = $rotated ? 're-issued (lost enrolment response)' : 'enrolled';
            ConsoleAudit::system('mgmt.enroll', "device {$device->rustdesk_id} {$what} for management from {$ip}", 'device', $device->rustdesk_id);
            DB::afterCommit(fn () => app(AlertService::class)->securityEvent('device_enrolled', $device,
                "Device {$what} for management from {$ip}", $ip));

            return ['status' => 200, 'body' => ['token' => $token]];
        });
    }

    /**
     * Authenticate an agent request: bearer → active token → live device
     * whose id and uuid match the body (spec §3: 401 for a bad token).
     */
    public function authenticate(Request $request): ?Device
    {
        $bearer = (string) $request->bearerToken();
        if ($bearer === '' || strlen($bearer) > 128) {
            return null;
        }

        $token = MgmtDeviceToken::where('token_hash', hash('sha256', $bearer))->active()->first();
        if ($token === null) {
            return null;
        }

        $device = DeviceIdentity::resolve((string) $request->input('id', ''), (string) $request->input('uuid', ''));
        if ($device === null || $device->id !== $token->device_id) {
            return null;
        }

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return $device;
    }

    /** Download/upload auth: bearer alone (GET has no body), device from the token. */
    public function deviceForBearer(Request $request): ?Device
    {
        $bearer = (string) $request->bearerToken();
        if ($bearer === '' || strlen($bearer) > 128) {
            return null;
        }
        $token = MgmtDeviceToken::where('token_hash', hash('sha256', $bearer))->active()->first();
        $device = $token?->device;
        if ($device === null || $device->trashed() || $device->status !== Device::STATUS_ACTIVE) {
            return null;
        }
        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return $device;
    }

    public static function hasActiveToken(Device $device): bool
    {
        return MgmtDeviceToken::where('device_id', $device->id)->active()->exists();
    }

    /** Admin reset: revoke; the next heartbeat carries enroll: 1. */
    public function reset(Device $device, User $by): int
    {
        $n = MgmtDeviceToken::where('device_id', $device->id)->active()
            ->update(['revoked_at' => now(), 'revoked_by' => $by->id, 'updated_at' => now()]);
        ConsoleAudit::record('mgmt.token.reset', "reset management token of {$device->rustdesk_id} ({$n} revoked)", 'device', $device->rustdesk_id);
        app(AlertService::class)->securityEvent('admin_action', $device, 'Management token reset by '.$by->username, 'token.reset');

        return $n;
    }
}
