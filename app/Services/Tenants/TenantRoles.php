<?php

// Modified by GIA Consulting: GIA RD multi-tenancy phase 3, tenant custom roles.

namespace App\Services\Tenants;

use App\Models\ConsoleAudit;
use App\Services\Mgmt\Access;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Custom roles a CLIENT ADMIN defines for its tenant's users (docs/gia/TENANTS.md, "Phase 3").
 *
 * Stored in gia_tenant_roles / gia_tenant_role_users, never the upstream
 * `roles` table. Rights are capped at the client admin's own:
 *  - at save time, a request for more than TenantContext::LEVELS (console)
 *    or ROLE_MGMT_CAP (mgmt), or for any ROLE_FORBIDDEN area, is REFUSED;
 *  - at evaluation time (TenantContext::roleOf) the stored JSON is clamped
 *    again, so a tampered row is still capped.
 *
 * Assignment: only to an editable member of the tenant (never the client
 * admin itself, another client admin, a super-admin or a user outside the
 * tenant); the optional scope must be one of the tenant's device groups.
 * Deleting a role that is assigned is REFUSED (unassign first).
 *
 * Role holders never manage roles: every method requires a client-admin session.
 */
final class TenantRoles
{
    /** @return \Illuminate\Support\Collection<int,object> the active tenant's roles, with holder counts */
    public static function list(): \Illuminate\Support\Collection
    {
        $ctx = self::requireClientAdmin();

        return DB::table('gia_tenant_roles')->where('tenant_id', $ctx->tenant()->id)->orderBy('name')->get()
            ->map(function ($r) {
                $r->console = TenantContext::clampConsole(json_decode((string) $r->console_levels, true) ?: []);
                $r->mgmt = TenantContext::clampMgmt(json_decode((string) $r->mgmt_levels, true) ?: []);
                $r->holders = DB::table('gia_tenant_role_users')->where('role_id', $r->id)->count();

                return $r;
            });
    }

    /**
     * Create ($id null) or update a role. Returns its id.
     *
     * @param  array<string,mixed>  $console
     * @param  array<string,mixed>  $mgmt
     */
    public static function save(?int $id, string $name, ?string $description, array $console, array $mgmt): int
    {
        $ctx = self::requireClientAdmin();
        $tenantId = (int) $ctx->tenant()->id;
        if ($id !== null) {
            self::find($ctx, $id); // another tenant's role, or none: 404
        }
        $name = trim($name);
        ($name !== '' && mb_strlen($name) <= 80) || throw new InvalidArgumentException(__('gia_tenants.err_role_name'));
        $description = $description !== null && trim($description) !== '' ? mb_substr(trim($description), 0, 255) : null;

        // Refuse anything beyond the client admin's own rights; never silently widen or store it.
        foreach ($console as $resource => $level) {
            in_array($resource, Permissions::CONSOLE_RESOURCES, true) || throw new InvalidArgumentException(__('gia_tenants.err_role_excess'));
            in_array($level, Permissions::LEVELS, true) || throw new InvalidArgumentException(__('gia_tenants.err_role_excess'));
            $cap = in_array($resource, TenantContext::ROLE_FORBIDDEN, true) ? 'none' : (TenantContext::LEVELS[$resource] ?? 'none');
            Permissions::rank($level) <= Permissions::rank($cap) || throw new InvalidArgumentException(__('gia_tenants.err_role_excess'));
        }
        foreach ($mgmt as $resource => $level) {
            in_array($resource, Access::RESOURCES, true) || throw new InvalidArgumentException(__('gia_tenants.err_role_excess'));
            in_array($level, Access::LEVELS, true) || throw new InvalidArgumentException(__('gia_tenants.err_role_excess'));
        }
        $console = TenantContext::clampConsole($console);
        $mgmt = TenantContext::clampMgmt($mgmt);

        $dupe = DB::table('gia_tenant_roles')->where('tenant_id', $tenantId)->where('name', $name)
            ->when($id !== null, fn ($q) => $q->where('id', '!=', $id))->exists();
        $dupe && throw new InvalidArgumentException(__('gia_tenants.err_role_dupe'));

        $values = [
            'name' => $name, 'description' => $description,
            'console_levels' => json_encode($console), 'mgmt_levels' => json_encode($mgmt), 'updated_at' => now(),
        ];
        $ctx->withoutTenant(function () use (&$id, $tenantId, $values, $ctx) {
            if ($id === null) {
                $id = (int) DB::table('gia_tenant_roles')->insertGetId($values + [
                    'tenant_id' => $tenantId, 'created_by' => $ctx->actor()?->id, 'created_at' => now(),
                ]);
            } else {
                DB::table('gia_tenant_roles')->where('id', $id)->where('tenant_id', $tenantId)->update($values);
            }
        });
        $ctx->flush();
        ConsoleAudit::record('tenant.role-save', 'Saved tenant role '.$name, 'tenant', $ctx->tenant()->slug);

        return (int) $id;
    }

    /** Refused while the role is assigned to anyone. */
    public static function delete(int $id): void
    {
        $ctx = self::requireClientAdmin();
        $role = self::find($ctx, $id);
        DB::table('gia_tenant_role_users')->where('role_id', $id)->exists()
            && throw new InvalidArgumentException(__('gia_tenants.err_role_in_use'));
        $ctx->withoutTenant(fn () => DB::table('gia_tenant_roles')->where('id', $id)->where('tenant_id', $ctx->tenant()->id)->delete());
        ConsoleAudit::record('tenant.role-delete', 'Deleted tenant role '.$role->name, 'tenant', $ctx->tenant()->slug);
    }

    /** Give $userId the role (replacing any role it had), optionally scoped to a device-group subtree. */
    public static function assign(int $userId, int $roleId, ?int $scopeGroupId = null): void
    {
        $ctx = self::requireClientAdmin();
        $role = self::find($ctx, $roleId);
        in_array($userId, $ctx->editableUserIds(), true) || abort(403, __('gia_tenants.denied_user'));
        if ($scopeGroupId !== null && $scopeGroupId !== 0) {
            in_array($scopeGroupId, $ctx->tenantDeviceGroupIds(), true) || abort(403, __('gia_tenants.denied_group'));
        } else {
            $scopeGroupId = null;
        }
        $ctx->withoutTenant(function () use ($ctx, $userId, $roleId, $scopeGroupId) {
            DB::table('gia_tenant_role_users')->updateOrInsert(['user_id' => $userId], [
                'tenant_id' => $ctx->tenant()->id, 'role_id' => $roleId, 'scope_device_group_id' => $scopeGroupId,
                'assigned_by' => $ctx->actor()?->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            // Their sessions end: a role change takes effect on their next sign-in, never mid-request with stale rights.
            DB::table('sessions')->where('user_id', $userId)->delete();
        });
        $ctx->flush();
        $username = (string) DB::table('users')->where('id', $userId)->value('username');
        ConsoleAudit::record('tenant.role-assign', 'Assigned tenant role '.$role->name.' to '.$username, 'tenant', $ctx->tenant()->slug);
    }

    public static function unassign(int $userId): void
    {
        $ctx = self::requireClientAdmin();
        in_array($userId, $ctx->editableUserIds(), true) || abort(403, __('gia_tenants.denied_user'));
        $ctx->withoutTenant(function () use ($ctx, $userId) {
            DB::table('gia_tenant_role_users')->where('user_id', $userId)->where('tenant_id', $ctx->tenant()->id)->delete();
            DB::table('sessions')->where('user_id', $userId)->delete();
        });
        $ctx->flush();
        $username = (string) DB::table('users')->where('id', $userId)->value('username');
        ConsoleAudit::record('tenant.role-unassign', 'Removed the tenant role of '.$username, 'tenant', $ctx->tenant()->slug);
    }

    /** @return array<int,object> assignments of the active tenant: user_id, role_id, scope */
    public static function assignments(): array
    {
        $ctx = self::requireClientAdmin();

        return DB::table('gia_tenant_role_users')->where('tenant_id', $ctx->tenant()->id)->get()->keyBy('user_id')->all();
    }

    private static function find(TenantContext $ctx, int $id): object
    {
        return DB::table('gia_tenant_roles')->where('id', $id)->where('tenant_id', $ctx->tenant()->id)->first() ?? abort(404);
    }

    /** Only a client admin (never a role holder, never outside a tenant session) manages roles. */
    public static function requireClientAdmin(): TenantContext
    {
        $ctx = TenantContext::get();
        $ctx->isClientAdminSession() || abort(403, __('gia_tenants.denied'));

        return $ctx;
    }
}
