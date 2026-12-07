<?php

// Modified by GIA Consulting: GIA RD multi-tenancy phase 2, nested sub-groups inside a tenant.

namespace App\Services\Tenants;

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\GiaTenant;
use App\Models\GroupAccess;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Sub-groups of a tenant (docs/gia/TENANTS.md, "Phase 2").
 *
 * Storage stays the upstream device_groups / user_groups rows; ownership and
 * the hierarchy (parent_id) live in gia_tenant_device_groups /
 * gia_tenant_user_groups. Every mutation here runs in a tenant session
 * (client admin, or a role holder with `group` rw), is validated against the
 * TenantContext first, and still passes the SQL write guard, which refuses a
 * group INSERT unless this class has armed a one-shot permit inside the same
 * transaction that writes the ownership row.
 *
 * Rules:
 *  - a parent must be a group of the same tenant that the actor reaches;
 *  - no cycles; at most TenantContext::MAX_DEPTH levels below the root;
 *  - root groups cannot be renamed, moved or deleted (super-admins rename the
 *    tenant on the Tenants page);
 *  - a role holder with a scope works strictly below its scope group;
 *  - deleting a sub-group that has sub-groups is REFUSED; its members
 *    (devices, users) MOVE TO THE PARENT; a device group that scopes a role
 *    assignment cannot be deleted.
 */
final class TenantGroups
{
    public const KINDS = ['device', 'user'];

    // ------------------------------------------------------------- reading --

    /**
     * The tree flattened depth-first for display: id, name, note, depth,
     * parent, root flag, member count.
     *
     * @param  'device'|'user'  $kind
     * @param  array<int,int>|null  $only  restrict to these ids (a role holder's subtree); depth stays absolute
     * @return array<int,array{id:int,name:string,note:?string,depth:int,parent:?int,root:bool,count:int}>
     */
    public static function flatTree(GiaTenant $tenant, string $kind, ?array $only = null): array
    {
        $tree = TenantContext::tree((int) $tenant->id, $kind);
        if ($only !== null) {
            $tree = array_intersect_key($tree, array_flip($only));
        }
        if ($tree === []) {
            return [];
        }
        $ids = array_keys($tree);
        $rows = DB::table($kind === 'user' ? 'user_groups' : 'device_groups')->whereIn('id', $ids)->get(['id', 'name', 'note'])->keyBy('id');
        $counts = $kind === 'user'
            ? DB::table('user_group_user')->whereIn('user_group_id', $ids)->selectRaw('user_group_id as g, count(*) as n')->groupBy('user_group_id')->pluck('n', 'g')
            : DB::table('devices')->whereIn('device_group_id', $ids)->whereNull('deleted_at')->selectRaw('device_group_id as g, count(*) as n')->groupBy('device_group_id')->pluck('n', 'g');
        $root = (int) ($kind === 'user' ? $tenant->root_user_group_id : $tenant->root_device_group_id);
        $full = TenantContext::tree((int) $tenant->id, $kind);

        $children = [];
        $tops = [];
        foreach ($tree as $id => $parent) {
            if ($parent !== null && array_key_exists($parent, $tree)) {
                $children[$parent][] = $id;
            } else {
                $tops[] = $id;
            }
        }
        $byName = fn (array $list) => collect($list)->sortBy(fn ($id) => mb_strtolower((string) ($rows[$id]->name ?? '')))->values()->all();
        $out = [];
        $walk = function (int $id) use (&$walk, &$out, $children, $rows, $counts, $root, $full, $byName) {
            $out[] = [
                'id' => $id,
                'name' => (string) ($rows[$id]->name ?? '#'.$id),
                'note' => $rows[$id]->note ?? null,
                'depth' => TenantContext::depth($full, $id),
                'parent' => $full[$id] ?? null,
                'root' => $id === $root,
                'count' => (int) ($counts[$id] ?? 0),
            ];
            foreach ($byName($children[$id] ?? []) as $c) {
                $walk($c);
            }
        };
        foreach ($byName($tops) as $t) {
            $walk($t);
        }

        return $out;
    }

    /** @return array<int,int> groups of this kind the active actor reaches */
    public static function reachable(TenantContext $ctx, string $kind): array
    {
        return $kind === 'user' ? $ctx->userGroupIds() : $ctx->deviceGroupIds();
    }

    /**
     * Groups the active actor may modify (rename/move/delete) or use as a
     * parent. A client admin: every tenant group (root only as a parent). A
     * role holder with a scope: strictly below its scope group (the scope
     * itself only as a parent).
     *
     * @return array<int,int>
     */
    public static function parentable(TenantContext $ctx, string $kind): array
    {
        return self::reachable($ctx, $kind);
    }

    // ------------------------------------------------------------ writing --

    /** Create a sub-group under $parentId. Returns the new group id. */
    public static function create(string $kind, int $parentId, string $name, ?string $note = null): int
    {
        $ctx = self::requireWriter();
        $kind = self::kind($kind);
        [$name, $note] = self::validName($name, $note);
        in_array($parentId, self::parentable($ctx, $kind), true) || self::refuse(__('gia_tenants.err_parent'), 403);
        $tree = TenantContext::tree((int) $ctx->tenant()->id, $kind);
        TenantContext::depth($tree, $parentId) + 1 <= TenantContext::MAX_DEPTH
            || self::refuse(__('gia_tenants.err_depth', ['max' => TenantContext::MAX_DEPTH]));

        $id = DB::transaction(function () use ($ctx, $kind, $parentId, $name, $note) {
            $table = $kind === 'user' ? 'user_groups' : 'device_groups';
            $ctx->permitGroupInsert($table);
            $group = $kind === 'user'
                ? UserGroup::create(['name' => $name, 'note' => $note])
                : DeviceGroup::create(['name' => $name, 'note' => $note]);
            // The ownership row, in the same transaction (the write guard
            // refuses the group INSERT above without the permit).
            $ctx->withoutTenant(fn () => DB::table($kind === 'user' ? 'gia_tenant_user_groups' : 'gia_tenant_device_groups')->insert([
                ($kind === 'user' ? 'user_group_id' : 'device_group_id') => $group->id,
                'tenant_id' => $ctx->tenant()->id,
                'parent_id' => $parentId,
                'created_at' => now(), 'updated_at' => now(),
            ]));

            return (int) $group->id;
        });
        $ctx->flush();
        ConsoleAudit::record('tenant.group-create', 'Created '.$kind.' sub-group '.$name, 'tenant', $ctx->tenant()->slug);

        return $id;
    }

    public static function rename(string $kind, int $id, string $name, ?string $note = null): void
    {
        $ctx = self::requireWriter();
        $kind = self::kind($kind);
        self::requireModifiable($ctx, $kind, $id);
        [$name, $note] = self::validName($name, $note);
        $model = $kind === 'user' ? UserGroup::findOrFail($id) : DeviceGroup::findOrFail($id);
        $old = $model->name;
        $model->update(['name' => $name, 'note' => $note]);
        ConsoleAudit::record('tenant.group-update', 'Renamed '.$kind.' sub-group '.$old.' to '.$name, 'tenant', $ctx->tenant()->slug);
    }

    /** Re-parent a sub-group (and its subtree) inside the tenant. */
    public static function move(string $kind, int $id, int $newParentId): void
    {
        $ctx = self::requireWriter();
        $kind = self::kind($kind);
        self::requireModifiable($ctx, $kind, $id);
        in_array($newParentId, self::parentable($ctx, $kind), true) || self::refuse(__('gia_tenants.err_parent'), 403);
        $tree = TenantContext::tree((int) $ctx->tenant()->id, $kind);
        $sub = TenantContext::subtree($tree, $id);
        in_array($newParentId, $sub, true) && self::refuse(__('gia_tenants.err_cycle'));
        $height = 0;
        foreach ($sub as $g) {
            $height = max($height, TenantContext::depth($tree, $g) - TenantContext::depth($tree, $id));
        }
        TenantContext::depth($tree, $newParentId) + 1 + $height <= TenantContext::MAX_DEPTH
            || self::refuse(__('gia_tenants.err_depth', ['max' => TenantContext::MAX_DEPTH]));

        [$table, $col] = self::ownership($kind);
        $ctx->withoutTenant(fn () => DB::table($table)->where($col, $id)->where('tenant_id', $ctx->tenant()->id)
            ->update(['parent_id' => $newParentId, 'updated_at' => now()]));
        $ctx->flush();
        ConsoleAudit::record('tenant.group-move', 'Moved '.$kind.' sub-group #'.$id.' under #'.$newParentId, 'tenant', $ctx->tenant()->slug);
    }

    /**
     * Delete a sub-group. Refused when it has sub-groups, or (device groups)
     * when it scopes a role assignment. Its devices / users move to the parent.
     */
    public static function delete(string $kind, int $id): void
    {
        $ctx = self::requireWriter();
        $kind = self::kind($kind);
        self::requireModifiable($ctx, $kind, $id);
        $tree = TenantContext::tree((int) $ctx->tenant()->id, $kind);
        count(TenantContext::subtree($tree, $id)) === 1 || self::refuse(__('gia_tenants.err_has_children'), 409);
        $parent = (int) $tree[$id];
        if ($kind === 'device') {
            DB::table('gia_tenant_role_users')->where('scope_device_group_id', $id)->exists()
                && self::refuse(__('gia_tenants.err_scope_in_use'), 409);
        }

        DB::transaction(function () use ($ctx, $kind, $id, $parent) {
            if ($kind === 'device') {
                $group = DeviceGroup::findOrFail($id);
                // Every device, trashed included, goes to the parent: never out of the tenant.
                Device::withTrashed()->where('device_group_id', $id)->update(['device_group_id' => $parent]);
                // Grant cleanups only when there is something to clean (each is a checked write).
                self::deleteIfAny(DB::table('device_group_user')->where('device_group_id', $id));
                self::deleteIfAny(DB::table('device_group_user_group')->where('device_group_id', $id));
                self::purgeAccess(GroupAccess::TARGET_DEVICE_GROUP, $id);
            } else {
                $group = UserGroup::findOrFail($id);
                $members = DB::table('user_group_user')->where('user_group_id', $id)->pluck('user_id')->map(fn ($u) => (int) $u)->all();
                $inParent = DB::table('user_group_user')->where('user_group_id', $parent)->pluck('user_id')->map(fn ($u) => (int) $u)->all();
                foreach (array_diff($members, $inParent) as $u) {
                    DB::table('user_group_user')->insert(['user_id' => $u, 'user_group_id' => $parent]);
                }
                self::deleteIfAny(DB::table('user_group_user')->where('user_group_id', $id));
                self::deleteIfAny(DB::table('device_group_user_group')->where('user_group_id', $id));
                self::purgeAccess(GroupAccess::ACCESSOR_USER_GROUP, $id);
            }
            $name = $group->name;
            // Children of THIS group (none: checked above) would otherwise be re-hung by the FK.
            $group->delete();
            ConsoleAudit::record('tenant.group-delete', 'Deleted '.($kind === 'user' ? 'user' : 'device').' sub-group '.$name.' (members moved to the parent)', 'tenant', $ctx->tenant()->slug);
        });
        $ctx->flush();
    }

    /** Move one device into a group of the tenant (both reachable by the actor). */
    public static function moveDevice(int $deviceId, int $groupId): void
    {
        $ctx = self::requireWriter('device');
        $ctx->ownsDevice($deviceId) || abort(404);
        in_array($groupId, $ctx->deviceGroupIds(), true) || self::refuse(__('gia_tenants.denied_group'), 403);
        $device = Device::withTrashed()->findOrFail($deviceId);
        $device->update(['device_group_id' => $groupId]);
        $ctx->flush();
        ConsoleAudit::record('tenant.device-move', 'Moved device '.$device->rustdesk_id.' to group #'.$groupId, 'tenant', $ctx->tenant()->slug);
    }

    /**
     * Move one user into a user group of the tenant: it leaves every other
     * group of THIS tenant (so membership stays unambiguous) and joins $groupId.
     */
    public static function moveUser(int $userId, int $groupId): void
    {
        $ctx = self::requireWriter('user');
        in_array($userId, $ctx->editableUserIds(), true) || self::refuse(__('gia_tenants.denied_user'), 403);
        in_array($groupId, $ctx->userGroupIds(), true) || self::refuse(__('gia_tenants.denied_group'), 403);
        DB::transaction(function () use ($ctx, $userId, $groupId) {
            // Join first, then leave: the user never stops being a tenant member mid-way.
            if (! DB::table('user_group_user')->where('user_id', $userId)->where('user_group_id', $groupId)->exists()) {
                DB::table('user_group_user')->insert(['user_id' => $userId, 'user_group_id' => $groupId]);
            }
            DB::table('user_group_user')->where('user_id', $userId)
                ->whereIn('user_group_id', array_values(array_diff($ctx->userGroupIds(), [$groupId])) ?: [0])->delete();
        });
        $ctx->flush();
        $name = (string) User::query()->whereKey($userId)->value('username');
        ConsoleAudit::record('tenant.user-move', 'Moved user '.$name.' to user group #'.$groupId, 'tenant', $ctx->tenant()->slug);
    }

    // ------------------------------------------------------------ helpers --

    private static function deleteIfAny(\Illuminate\Database\Query\Builder $q): void
    {
        if ((clone $q)->exists()) {
            $q->delete();
        }
    }

    private static function purgeAccess(string $type, int $id): void
    {
        $any = GroupAccess::query()
            ->where(fn ($q) => $q->where('accessor_type', $type)->where('accessor_id', $id))
            ->orWhere(fn ($q) => $q->where('target_type', $type)->where('target_id', $id))
            ->exists();
        if ($any) {
            GroupAccess::purgeFor($type, $id);
        }
    }

    /**
     * The tenant session that may write groups: a client admin, or a role
     * holder whose clamped role has `group` rw (and `device`/`user` rw for
     * member moves).
     */
    public static function requireWriter(string $area = 'group'): TenantContext
    {
        $ctx = TenantContext::get();
        $ctx->active() || abort(403, __('gia_tenants.denied'));
        $ctx->allows($area, 'rw') || abort(403, __('gia_tenants.denied'));

        return $ctx;
    }

    /** Not the root; reachable; and for a scoped role holder strictly below its scope. */
    private static function requireModifiable(TenantContext $ctx, string $kind, int $id): void
    {
        in_array($id, self::reachable($ctx, $kind), true) || abort(404);
        $tenant = $ctx->tenant();
        $root = (int) ($kind === 'user' ? $tenant->root_user_group_id : $tenant->root_device_group_id);
        $id !== $root || self::refuse(__('gia_tenants.root_group_locked'), 409);
        if ($kind === 'device' && ($scope = $ctx->role()['scope'] ?? null) !== null && $id === (int) $scope) {
            self::refuse(__('gia_tenants.err_scope_locked'), 403);
        }
    }

    /** @return array{0: string, 1: ?string} */
    private static function validName(string $name, ?string $note): array
    {
        $name = trim($name);
        ($name !== '' && mb_strlen($name) <= 255) || self::refuse(__('gia_tenants.err_group_name'));
        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null;

        return [$name, $note];
    }

    private static function kind(string $kind): string
    {
        in_array($kind, self::KINDS, true) || self::refuse(__('gia_tenants.denied_group'));

        return $kind;
    }

    /** @return array{0: string, 1: string} */
    private static function ownership(string $kind): array
    {
        return $kind === 'user' ? ['gia_tenant_user_groups', 'user_group_id'] : ['gia_tenant_device_groups', 'device_group_id'];
    }

    /** Business-rule refusal: InvalidArgumentException (422 for forms), or an HTTP status. */
    private static function refuse(string $message, int $status = 0): never
    {
        if ($status > 0) {
            abort($status, $message);
        }
        throw new InvalidArgumentException($message);
    }
}
