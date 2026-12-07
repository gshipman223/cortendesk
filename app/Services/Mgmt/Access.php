<?php

// Modified by GIA Consulting: GIA RD remote management, permission levels.

namespace App\Services\Mgmt;

use App\Models\Device;
use App\Models\MgmtRolePermission;
use App\Models\User;

/**
 * Management permissions (docs/gia/OPERATOR-GUIDE.md "Permissions").
 *
 * Three areas — manage (status, power, session, info, files), scripts and
 * software — each at none | viewer | operator | admin. Super-admins
 * (users.is_admin) are admin everywhere. A delegated role gets what its
 * mgmt_role_permissions rows say; a role without rows, and a user without a
 * role, get none: remote management fails closed and is never inherited from
 * the upstream device permission.
 *
 * Device visibility is never widened: every check that names a device also
 * requires Device::visibleTo().
 */
final class Access
{
    public const RESOURCES = ['manage', 'scripts', 'software'];

    public const LEVELS = ['none', 'viewer', 'operator', 'admin'];

    /** @var array<int,array<string,string>> */
    private static array $memo = [];

    public static function flush(): void
    {
        self::$memo = [];
    }

    public static function rank(string $level): int
    {
        return max(0, (int) array_search($level, self::LEVELS, true));
    }

    public static function level(?User $user, string $resource): string
    {
        if ($user === null || ! $user->is_active) {
            return 'none';
        }
        if ($user->is_admin) {
            return 'admin';
        }
        // Client admins (docs/gia/TENANTS.md): admin level, but only ever over their
        // tenant's devices (Device scopes) and never over the global libraries
        // (route + Livewire allowlists in App\Services\Tenants). Tenant-role holders
        // (phase 3): their role's level, clamped to the client admin's own at every
        // evaluation, over their tenant (or scope subtree) devices only.
        if (($tenantLevel = \App\Services\Tenants\TenantContext::mgmtLevelFor($user, $resource)) !== null) {
            return $tenantLevel;
        }
        if (! $user->role_id) {
            return 'none';
        }

        $levels = self::$memo[$user->id] ??= MgmtRolePermission::where('role_id', $user->role_id)
            ->pluck('level', 'resource')->all();
        $level = $levels[$resource] ?? 'none';

        return in_array($level, self::LEVELS, true) ? $level : 'none';
    }

    public static function allows(?User $user, string $resource, string $level = 'viewer'): bool
    {
        return self::rank(self::level($user, $resource)) >= self::rank($level);
    }

    /** May this user see the Manage tab / any management screen at all? */
    public static function any(?User $user): bool
    {
        foreach (self::RESOURCES as $r) {
            if (self::allows($user, $r, 'viewer')) {
                return true;
            }
        }

        return false;
    }

    public static function canSeeDevice(?User $user, Device|int $device): bool
    {
        if ($user === null) {
            return false;
        }
        $id = $device instanceof Device ? $device->id : $device;

        return Device::query()->visibleTo($user)->whereKey($id)->exists();
    }

    /** May the user create this action on devices (permission only; visibility checked separately)? */
    public static function canRun(?User $user, string $action): bool
    {
        [$resource, $level] = Actions::permission($action);

        return self::allows($user, $resource, $level);
    }
}
