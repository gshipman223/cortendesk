<?php

// Modified by GIA Consulting: GIA RD multi-tenancy (client admins), phase 1; phase 3 role cleanup on appoint.

namespace App\Services\Tenants;

use App\Models\ConsoleAudit;
use App\Models\DeviceGroup;
use App\Models\GiaTenant;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Tenant administration, for super-admins only (the Tenants page). Callers
 * must have checked users.is_admin; every method re-checks it as well.
 */
final class TenantManager
{
    /** Create a tenant with its root user group and root device group, atomically. */
    public static function create(User $by, string $name, ?string $slug = null): GiaTenant
    {
        self::requireAdmin($by);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 160) {
            throw new InvalidArgumentException(__('gia_tenants.err_name'));
        }
        $slug = Str::slug($slug !== null && trim($slug) !== '' ? $slug : $name) ?: 'tenant';
        $slug = mb_substr($slug, 0, 80);
        if (GiaTenant::where('slug', $slug)->exists()) {
            throw new InvalidArgumentException(__('gia_tenants.err_slug'));
        }

        $tenant = DB::transaction(function () use ($by, $name, $slug) {
            $ug = UserGroup::create(['name' => $name.' users', 'note' => 'GIA RD tenant root ('.$slug.')']);
            $dg = DeviceGroup::create(['name' => $name.' devices', 'note' => 'GIA RD tenant root ('.$slug.')']);
            $tenant = GiaTenant::create([
                'name' => $name, 'slug' => $slug,
                'root_user_group_id' => $ug->id, 'root_device_group_id' => $dg->id, 'created_by' => $by->id,
            ]);
            $now = now();
            DB::table('gia_tenant_user_groups')->insert(['user_group_id' => $ug->id, 'tenant_id' => $tenant->id, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('gia_tenant_device_groups')->insert(['device_group_id' => $dg->id, 'tenant_id' => $tenant->id, 'created_at' => $now, 'updated_at' => $now]);

            return $tenant;
        });

        ConsoleAudit::record('tenant.create', 'Created tenant '.$name.' ('.$slug.')', 'tenant', $slug);

        return $tenant;
    }

    public static function rename(User $by, GiaTenant $tenant, string $name): void
    {
        self::requireAdmin($by);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 160) {
            throw new InvalidArgumentException(__('gia_tenants.err_name'));
        }
        $old = $tenant->name;
        $tenant->update(['name' => $name]);
        ConsoleAudit::record('tenant.rename', 'Renamed tenant '.$old.' to '.$name, 'tenant', $tenant->slug);
    }

    /**
     * Make an existing user the tenant's client admin. Refused for a
     * super-admin, a client admin of any tenant, and a member of another
     * tenant's groups (membership must be unambiguous).
     */
    public static function appoint(User $by, GiaTenant $tenant, User $user): void
    {
        self::requireAdmin($by);
        if ($user->is_admin) {
            throw new InvalidArgumentException(__('gia_tenants.err_appoint_admin'));
        }
        if (DB::table('gia_tenant_admins')->where('user_id', $user->id)->exists()) {
            throw new InvalidArgumentException(__('gia_tenants.err_already_admin'));
        }
        $elsewhere = DB::table('user_group_user')
            ->join('gia_tenant_user_groups', 'gia_tenant_user_groups.user_group_id', '=', 'user_group_user.user_group_id')
            ->where('user_group_user.user_id', $user->id)
            ->where('gia_tenant_user_groups.tenant_id', '!=', $tenant->id)
            ->exists();
        if ($elsewhere) {
            throw new InvalidArgumentException(__('gia_tenants.err_other_tenant'));
        }
        // Phase 3: a client admin holds no tenant role (its own rights outrank any); drop one in THIS tenant,
        // refuse a role of another tenant (membership must be unambiguous).
        if (DB::table('gia_tenant_role_users')->where('user_id', $user->id)->where('tenant_id', '!=', $tenant->id)->exists()) {
            throw new InvalidArgumentException(__('gia_tenants.err_other_tenant'));
        }
        DB::table('gia_tenant_role_users')->where('user_id', $user->id)->delete();
        $now = now();
        DB::table('gia_tenant_admins')->insert([
            'user_id' => $user->id, 'tenant_id' => $tenant->id, 'appointed_by' => $by->id, 'created_at' => $now, 'updated_at' => $now,
        ]);
        ConsoleAudit::record('tenant.admin-appoint', 'Appointed '.$user->username.' client admin of '.$tenant->name, 'tenant', $tenant->slug);
    }

    /** Create a new user (inside the tenant's root user group) and appoint it. */
    public static function appointNew(User $by, GiaTenant $tenant, array $data): User
    {
        self::requireAdmin($by);

        return DB::transaction(function () use ($by, $tenant, $data) {
            $user = User::create([
                'username' => $data['username'],
                'name' => ($data['name'] ?? '') !== '' ? $data['name'] : null,
                'email' => ($data['email'] ?? '') !== '' ? $data['email'] : null,
                'password' => $data['password'],
                'is_admin' => false,
                'is_active' => true,
            ]);
            $user->groups()->attach($tenant->root_user_group_id);
            self::appoint($by, $tenant, $user);

            return $user;
        });
    }

    public static function remove(User $by, GiaTenant $tenant, User $user): void
    {
        self::requireAdmin($by);
        $deleted = DB::table('gia_tenant_admins')->where('tenant_id', $tenant->id)->where('user_id', $user->id)->delete();
        if ($deleted) {
            // The account keeps nothing it held as client admin; end its sessions
            // so a stale console tab cannot keep acting.
            DB::table('sessions')->where('user_id', $user->id)->delete();
            ConsoleAudit::record('tenant.admin-remove', 'Removed '.$user->username.' as client admin of '.$tenant->name, 'tenant', $tenant->slug);
        }
    }

    /** @return array{devices: int, users: int, device_groups: int, user_groups: int, admins: int} */
    public static function counts(GiaTenant $tenant): array
    {
        $dg = $tenant->deviceGroupIds();
        $ug = $tenant->userGroupIds();

        return [
            'devices' => DB::table('devices')->whereIn('device_group_id', $dg ?: [0])->whereNull('deleted_at')->count(),
            'users' => DB::table('user_group_user')->whereIn('user_group_id', $ug ?: [0])->distinct()->count('user_id'),
            'device_groups' => count($dg),
            'user_groups' => count($ug),
            'admins' => count($tenant->adminIds()),
        ];
    }

    private static function requireAdmin(User $by): void
    {
        abort_unless($by->is_admin, 403);
    }
}
