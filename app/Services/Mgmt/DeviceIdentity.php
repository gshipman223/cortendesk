<?php

// Modified by GIA Consulting: GIA RD remote management.

namespace App\Services\Mgmt;

use App\Models\Device;

/**
 * Device lookup + uuid pinning for the management endpoints.
 *
 * uuidMatches() is a verbatim copy of SyncController::uuidMatches (private
 * upstream, not editable here) so the heartbeat middleware decides exactly as
 * the heartbeat did. The management endpoints are STRICTER: an empty uuid on
 * either side never matches (strictMatch), because a token or a job must be
 * pinned to one machine, and "" would otherwise match every device.
 */
class DeviceIdentity
{
    public static function uuidMatches(string $stored, string $sent): bool
    {
        if ($stored === '' || $sent === '') {
            return true;
        }

        if (hash_equals($stored, $sent)) {
            return true;
        }

        $decodedSent = base64_decode($sent, true);
        if ($decodedSent !== false && hash_equals($stored, rtrim($decodedSent, "\0"))) {
            return true;
        }

        $decodedStored = base64_decode($stored, true);

        return $decodedStored !== false && hash_equals(rtrim($decodedStored, "\0"), $sent);
    }

    public static function strictMatch(?string $stored, string $sent): bool
    {
        return (string) $stored !== '' && $sent !== '' && self::uuidMatches((string) $stored, $sent);
    }

    /**
     * The live, approved device for (id, uuid), or null. Same checks as the
     * heartbeat: exists, not recycled, uuid pinned — plus approved and a
     * non-empty uuid.
     */
    public static function resolve(string $id, string $uuid): ?Device
    {
        if ($id === '' || $uuid === '') {
            return null;
        }

        $device = Device::withTrashed()->where('rustdesk_id', $id)->first();

        if ($device === null || $device->trashed() || $device->status !== Device::STATUS_ACTIVE) {
            return null;
        }

        return self::strictMatch($device->uuid, $uuid) ? $device : null;
    }
}
