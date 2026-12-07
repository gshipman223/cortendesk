<?php

// Modified by GIA Consulting: GIA RD multi-tenancy (client admins), phase 1; sub-groups (phase 2), tenant roles (phase 3).

namespace App\Services\Tenants;

use App\Models\GiaTenant;
use App\Models\User;
use App\Services\Mgmt\Access;
use App\Support\Permissions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Who is a client admin, of which tenant, and what that tenant contains.
 *
 * Client-admin rights are COMPUTED here, never stored as upstream grants or
 * roles (docs/gia/TENANTS.md). One instance per application (container
 * singleton, so every test and every php-fpm request starts clean), with the
 * tenant's id sets memoised for the request and flushed by the write guard
 * after any write that can change them.
 *
 * "Active" means: the current HTTP request is a client-admin session, set by
 * App\Http\Middleware\GiaTenantGate. Only then do the Eloquent scopes, the
 * Livewire guard and the write guard apply. Super-admins and ordinary users
 * never activate it, so their behaviour is unchanged.
 */
final class TenantContext
{
    /**
     * Console areas a client admin holds inside its tenant (upstream
     * Permissions vocabulary). Everything else is none: settings, strategies,
     * API tokens. Groups are rw since phase 2, but only ever tenant-scoped
     * (TenantScopes, TenantWriteGuard, TenantGroups).
     */
    public const LEVELS = [
        'device' => 'rw',
        'user' => 'rw',
        'group' => 'rw',
        'address_book' => 'rw',
        'audit' => 'rw',
        'strategy' => 'none',
        'setting' => 'none',
        'token' => 'none',
    ];

    /** Console areas a tenant role can NEVER grant, whatever is stored (phase 3). */
    public const ROLE_FORBIDDEN = ['strategy', 'setting', 'token'];

    /** Mgmt level a tenant role is capped at: the client admin's own. */
    public const ROLE_MGMT_CAP = 'admin';

    /** Sub-groups may sit at most this many levels below the tenant root (root = level 0). */
    public const MAX_DEPTH = 5;

    /** @var array<int,?int> user id => tenant id of which they are client admin */
    private array $adminOf = [];

    /** @var array<int,?array> user id => resolved tenant role (see roleOf()) */
    private array $roleOf = [];

    /** The active tenant role, or null when the actor is a client admin. */
    private ?array $role = null;

    /** @var array<string,int> one-shot permits for a group INSERT (TenantGroups only) */
    private array $groupInsertPermits = [];

    private ?User $actor = null;

    private ?GiaTenant $tenant = null;

    private int $suspended = 0;

    /** @var array<string,mixed> */
    private array $memo = [];

    /** @var array<int,int> users created by the actor during this request */
    private array $createdUserIds = [];

    public static function get(): self
    {
        return app(self::class);
    }

    // ------------------------------------------------------------ lookups --

    /**
     * Tenant id this user is client admin of, or null. A super-admin is never
     * treated as a client admin (is_admin outranks; the Tenants page refuses
     * to appoint one).
     */
    public function adminTenantId(?User $user): ?int
    {
        if ($user === null || $user->is_admin || ! $user->exists) {
            return null;
        }
        $id = (int) $user->getKey();
        if (! array_key_exists($id, $this->adminOf)) {
            try {
                $tenant = DB::table('gia_tenant_admins')->where('user_id', $id)->value('tenant_id');
            } catch (QueryException) {
                $tenant = null; // tables not migrated (yet): nobody is a client admin
            }
            $this->adminOf[$id] = $tenant === null ? null : (int) $tenant;
        }

        return $this->adminOf[$id];
    }

    public static function isClientAdmin(?User $user): bool
    {
        return self::get()->adminTenantId($user) !== null;
    }

    /**
     * The tenant role this user holds (phase 3), resolved and CLAMPED, or null.
     * Never for a super-admin or a client admin (they outrank a role).
     *
     * The stored levels are never trusted: they are clamped here against the
     * client admin's own rights (LEVELS, ROLE_FORBIDDEN, ROLE_MGMT_CAP) on
     * every evaluation. A holder who is not (or no longer) an unambiguous
     * member of the role's tenant, or whose scope group is not the tenant's,
     * gets nothing at all ("void"): fail closed, never back to upstream rights.
     *
     * @return array{tenant: int, role: int, scope: ?int, console: array<string,string>, mgmt: array<string,string>, void: bool}|null
     */
    public function roleOf(?User $user): ?array
    {
        if ($user === null || $user->is_admin || ! $user->exists || $this->adminTenantId($user) !== null) {
            return null;
        }
        $id = (int) $user->getKey();
        if (array_key_exists($id, $this->roleOf)) {
            return $this->roleOf[$id];
        }
        try {
            $row = DB::table('gia_tenant_role_users as ru')
                ->leftJoin('gia_tenant_roles as r', 'r.id', '=', 'ru.role_id')
                ->where('ru.user_id', $id)
                ->first(['ru.tenant_id', 'ru.role_id', 'ru.scope_device_group_id', 'r.tenant_id as role_tenant', 'r.console_levels', 'r.mgmt_levels']);
        } catch (QueryException) {
            $row = null; // tables not migrated (yet): nobody holds a tenant role
        }
        if ($row === null) {
            return $this->roleOf[$id] = null;
        }

        $tenantId = (int) $row->tenant_id;
        $scope = $row->scope_device_group_id === null ? null : (int) $row->scope_device_group_id;
        $void = (int) $row->role_tenant !== $tenantId
            || ! self::isMemberOf($id, $tenantId)
            || ($scope !== null && ! in_array($scope, self::tenantDeviceGroups($tenantId), true));

        return $this->roleOf[$id] = [
            'tenant' => $tenantId,
            'role' => (int) $row->role_id,
            'scope' => $scope,
            'console' => $void ? self::clampConsole([]) : self::clampConsole(self::decode($row->console_levels)),
            'mgmt' => $void ? self::clampMgmt([]) : self::clampMgmt(self::decode($row->mgmt_levels)),
            'void' => $void,
        ];
    }

    /** Tenant of a client admin or of a tenant-role holder: the users whose sessions are tenant-bound. */
    public function principalTenantId(?User $user): ?int
    {
        return $this->adminTenantId($user) ?? $this->roleOf($user)['tenant'] ?? null;
    }

    /** Hook for User::consoleAllows()/consoleLevel(): the computed level, or null for everyone else. */
    public static function levelFor(User $user, string $resource): ?string
    {
        $ctx = self::get();
        if ($ctx->adminTenantId($user) !== null) {
            return self::LEVELS[$resource] ?? 'none';
        }
        if (($role = $ctx->roleOf($user)) !== null) {
            return $role['console'][$resource] ?? 'none';
        }

        return null;
    }

    /** Hook for User::accessibleDeviceGroupIds(): the tenant's groups (or the role's subtree), or null for everyone else. */
    public static function deviceGroupIdsFor(User $user): ?array
    {
        $ctx = self::get();
        $tenantId = $ctx->adminTenantId($user);
        if ($tenantId !== null) {
            return self::tenantDeviceGroups($tenantId);
        }
        if (($role = $ctx->roleOf($user)) !== null) {
            return self::roleDeviceGroups($role);
        }

        return null;
    }

    /** Hook for Mgmt\Access::level(): admin for a client admin, the clamped role level for a holder, else null. */
    public static function mgmtLevelFor(User $user, string $resource): ?string
    {
        $ctx = self::get();
        if ($ctx->adminTenantId($user) !== null) {
            return self::ROLE_MGMT_CAP;
        }
        if (($role = $ctx->roleOf($user)) !== null) {
            return $role['mgmt'][$resource] ?? 'none';
        }

        return null;
    }

    // ----------------------------------------------------------- clamping --

    /**
     * A console matrix clamped to what a client admin itself holds, with the
     * forbidden areas forced to none. Unknown keys dropped, bad values none.
     *
     * @return array<string,string>
     */
    public static function clampConsole(array $levels): array
    {
        $out = [];
        foreach (Permissions::normalize($levels, Permissions::CONSOLE_RESOURCES) as $resource => $level) {
            $cap = in_array($resource, self::ROLE_FORBIDDEN, true) ? 'none' : (self::LEVELS[$resource] ?? 'none');
            $out[$resource] = Permissions::rank($level) <= Permissions::rank($cap) ? $level : $cap;
        }

        return $out;
    }

    /** @return array<string,string> mgmt levels clamped to ROLE_MGMT_CAP */
    public static function clampMgmt(array $levels): array
    {
        $out = [];
        foreach (Access::RESOURCES as $resource) {
            $level = $levels[$resource] ?? 'none';
            $level = is_string($level) && in_array($level, Access::LEVELS, true) ? $level : 'none';
            $out[$resource] = Access::rank($level) <= Access::rank(self::ROLE_MGMT_CAP) ? $level : self::ROLE_MGMT_CAP;
        }

        return $out;
    }

    private static function decode(mixed $json): array
    {
        $v = is_string($json) ? json_decode($json, true) : null;

        return is_array($v) ? $v : [];
    }

    // -------------------------------------------------------------- trees --

    /** @return array<int,int> every device group the tenant owns */
    public static function tenantDeviceGroups(int $tenantId): array
    {
        return DB::table('gia_tenant_device_groups')->where('tenant_id', $tenantId)
            ->pluck('device_group_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * The tenant's tree as child => parent. A non-root group whose parent is
     * missing (or not the tenant's) hangs under the root; the root has null.
     *
     * @param  'device'|'user'  $kind
     * @return array<int,?int>
     */
    public static function tree(int $tenantId, string $kind): array
    {
        [$table, $col, $rootCol] = $kind === 'user'
            ? ['gia_tenant_user_groups', 'user_group_id', 'root_user_group_id']
            : ['gia_tenant_device_groups', 'device_group_id', 'root_device_group_id'];
        $root = (int) DB::table('gia_tenants')->where('id', $tenantId)->value($rootCol);
        $rows = DB::table($table)->where('tenant_id', $tenantId)->pluck('parent_id', $col);
        $map = [];
        foreach ($rows as $id => $parent) {
            $map[(int) $id] = $parent === null ? null : (int) $parent;
        }
        foreach ($map as $id => $parent) {
            if ($id === $root) {
                $map[$id] = null;
            } elseif ($parent === null || $parent === $id || ! array_key_exists($parent, $map)) {
                $map[$id] = array_key_exists($root, $map) ? $root : null;
            }
        }
        // Break any cycle written behind our back: a group that cannot reach the root hangs under it.
        foreach (array_keys($map) as $id) {
            $seen = [];
            $cur = $id;
            while ($cur !== null && ! isset($seen[$cur])) {
                $seen[$cur] = true;
                $cur = $map[$cur] ?? null;
            }
            if ($cur !== null && $id !== $root) {
                $map[$id] = $root;
            }
        }

        return $map;
    }

    /** @param array<int,?int> $tree @return array<int,int> $id and everything below it */
    public static function subtree(array $tree, int $id): array
    {
        if (! array_key_exists($id, $tree)) {
            return [];
        }
        $out = [$id];
        for ($i = 0; $i < count($out); $i++) {
            foreach ($tree as $child => $parent) {
                if ($parent === $out[$i] && ! in_array($child, $out, true)) {
                    $out[] = $child;
                }
            }
        }

        return $out;
    }

    /** @param array<int,?int> $tree */
    public static function depth(array $tree, int $id): int
    {
        $d = 0;
        while (($tree[$id] ?? null) !== null && $d <= count($tree)) {
            $id = $tree[$id];
            $d++;
        }

        return $d;
    }

    /** @return array<int,int> the device groups a role holder reaches: the scope subtree, or the whole tenant */
    private static function roleDeviceGroups(array $role): array
    {
        if ($role['void']) {
            return [];
        }
        if ($role['scope'] === null) {
            return self::tenantDeviceGroups($role['tenant']);
        }

        return self::subtree(self::tree($role['tenant'], 'device'), $role['scope']);
    }

    /** Unambiguous member of the tenant: in one of its user groups and in no other tenant's. */
    private static function isMemberOf(int $userId, int $tenantId): bool
    {
        $tenants = DB::table('user_group_user')
            ->join('gia_tenant_user_groups', 'gia_tenant_user_groups.user_group_id', '=', 'user_group_user.user_group_id')
            ->where('user_group_user.user_id', $userId)
            ->distinct()->pluck('gia_tenant_user_groups.tenant_id')->map(fn ($id) => (int) $id)->all();

        return $tenants === [$tenantId];
    }

    // --------------------------------------------------------- activation --

    /** Activate for a client admin ($role null) or a tenant-role holder (its resolved roleOf()). */
    public function activate(User $actor, int $tenantId, ?array $role = null): void
    {
        $this->actor = $actor;
        $this->tenant = GiaTenant::query()->findOrFail($tenantId);
        $this->role = $role;
        $this->memo = [];
        $this->createdUserIds = [];
        $this->groupInsertPermits = [];
    }

    /** Activate for whoever this user is (client admin or role holder); false when neither. */
    public function activateFor(User $user): bool
    {
        if (($tenantId = $this->adminTenantId($user)) !== null) {
            $this->activate($user, $tenantId);

            return true;
        }
        if (($role = $this->roleOf($user)) !== null) {
            $this->activate($user, $role['tenant'], $role);

            return true;
        }

        return false;
    }

    public function deactivate(): void
    {
        $this->actor = null;
        $this->tenant = null;
        $this->role = null;
        $this->memo = [];
        $this->createdUserIds = [];
        $this->adminOf = [];
        $this->roleOf = [];
        $this->groupInsertPermits = [];
    }

    /** The active actor holds a tenant role (not a client admin). */
    public function isRoleHolder(): bool
    {
        return $this->active() && $this->role !== null;
    }

    /** The active actor is the tenant's client admin. */
    public function isClientAdminSession(): bool
    {
        return $this->active() && $this->role === null;
    }

    /** @return array<string,mixed>|null the active role (resolved, clamped) */
    public function role(): ?array
    {
        return $this->role;
    }

    /** The active actor's console level for an area (clamped role levels for a holder). */
    public function level(string $resource): string
    {
        if ($this->role !== null) {
            return $this->role['console'][$resource] ?? 'none';
        }

        return self::LEVELS[$resource] ?? 'none';
    }

    public function allows(string $resource, string $level = 'r'): bool
    {
        return Permissions::satisfies($this->level($resource), $level);
    }

    /** One-shot permit for the next INSERT into device_groups/user_groups (TenantGroups, inside its transaction). */
    public function permitGroupInsert(string $table): void
    {
        $this->groupInsertPermits[$table] = ($this->groupInsertPermits[$table] ?? 0) + 1;
    }

    public function consumeGroupInsert(string $table): bool
    {
        if (($this->groupInsertPermits[$table] ?? 0) < 1) {
            return false;
        }
        $this->groupInsertPermits[$table]--;

        return true;
    }

    public function active(): bool
    {
        return $this->tenant !== null && $this->suspended === 0;
    }

    /** Run something with the tenant scopes and guards off (internal bookkeeping only). */
    public function withoutTenant(callable $fn): mixed
    {
        $this->suspended++;
        try {
            return $fn();
        } finally {
            $this->suspended--;
        }
    }

    public function actor(): ?User
    {
        return $this->actor;
    }

    public function tenant(): ?GiaTenant
    {
        return $this->tenant;
    }

    public function flush(): void
    {
        $this->memo = [];
    }

    public function noteCreatedUser(int $id): void
    {
        $this->createdUserIds[] = $id;
        $this->memo = [];
    }

    // ------------------------------------------------------- tenant sets --

    /**
     * Device groups the active actor reaches: the whole tenant for a client
     * admin, the scope subtree (or whole tenant) for a role holder. Every
     * scope and guard uses this set.
     *
     * @return array<int,int>
     */
    public function deviceGroupIds(): array
    {
        if ($this->role !== null) {
            return $this->memo['dg'] ??= self::roleDeviceGroups($this->role);
        }

        return $this->memo['dg'] ??= $this->tenantDeviceGroupIds();
    }

    /** @return array<int,int> every device group of the tenant, whoever is acting */
    public function tenantDeviceGroupIds(): array
    {
        return $this->memo['tdg'] ??= self::tenantDeviceGroups((int) ($this->tenant?->id ?? 0));
    }

    /** Where a device with "no group" lands: the role's scope group, else the tenant root. */
    public function defaultDeviceGroupId(): int
    {
        return (int) ($this->role['scope'] ?? $this->tenant?->root_device_group_id ?? 0);
    }

    /** @return array<int,int> */
    public function userGroupIds(): array
    {
        return $this->memo['ug'] ??= DB::table('gia_tenant_user_groups')
            ->where('tenant_id', $this->tenant?->id ?? 0)
            ->pluck('user_group_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Every device of the tenant, trashed and pending included. @return array<int,int> */
    public function deviceIds(): array
    {
        return $this->memo['dev'] ??= DB::table('devices')
            ->whereIn('device_group_id', $this->deviceGroupIds() ?: [0])
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<int,string> */
    public function rustdeskIds(): array
    {
        return $this->memo['rid'] ??= DB::table('devices')
            ->whereIn('device_group_id', $this->deviceGroupIds() ?: [0])
            ->pluck('rustdesk_id')->map(fn ($id) => (string) $id)->all();
    }

    /** @return array<int,int> client admins of ANY tenant */
    public function allClientAdminIds(): array
    {
        return $this->memo['alladm'] ??= DB::table('gia_tenant_admins')
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<int,int> this tenant's client admins */
    public function adminIds(): array
    {
        return $this->memo['adm'] ??= DB::table('gia_tenant_admins')
            ->where('tenant_id', $this->tenant?->id ?? 0)
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Ordinary members: in one of the tenant's user groups, not a super-admin,
     * not a client admin of anyone, and not ALSO in another tenant's group
     * (ambiguous membership fails closed: nobody's tenant may touch them).
     *
     * @return array<int,int>
     */
    public function memberUserIds(): array
    {
        if (isset($this->memo['mem'])) {
            return $this->memo['mem'];
        }
        $tid = $this->tenant?->id ?? 0;
        $inTenant = DB::table('user_group_user')->whereIn('user_group_id', $this->userGroupIds() ?: [0])
            ->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $inOther = DB::table('user_group_user')
            ->join('gia_tenant_user_groups', 'gia_tenant_user_groups.user_group_id', '=', 'user_group_user.user_group_id')
            ->where('gia_tenant_user_groups.tenant_id', '!=', $tid)
            ->distinct()->pluck('user_group_user.user_id')->map(fn ($id) => (int) $id)->all();
        // A holder of another tenant's role is never ours either (phase 3).
        $inOther = array_merge($inOther, DB::table('gia_tenant_role_users')->where('tenant_id', '!=', $tid)
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        $admins = DB::table('users')->where('is_admin', true)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $ids = array_diff($inTenant, $inOther, $admins, $this->allClientAdminIds());
        $ids = array_values(array_unique(array_merge($ids, array_diff($this->createdUserIds, $admins))));

        return $this->memo['mem'] = $ids;
    }

    /** Users a client admin may see: members, its tenant's client admins, itself. @return array<int,int> */
    public function visibleUserIds(): array
    {
        return $this->memo['vis'] ??= array_values(array_unique(array_merge(
            $this->memberUserIds(),
            $this->adminIds(),
            $this->actor ? [(int) $this->actor->id] : [],
        )));
    }

    /** @return array<int,int> members holding one of this tenant's roles */
    public function roleHolderIds(): array
    {
        return $this->memo['rh'] ??= DB::table('gia_tenant_role_users')->where('tenant_id', $this->tenant?->id ?? 0)
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Users the actor may create/edit/disable/delete: members only, never
     * itself or any client admin. A role holder additionally never touches
     * another role holder (taking over a better-placed account would be an
     * escalation).
     *
     * @return array<int,int>
     */
    public function editableUserIds(): array
    {
        return $this->memo['edit'] ??= array_values(array_diff(
            $this->memberUserIds(),
            $this->allClientAdminIds(),
            $this->actor ? [(int) $this->actor->id] : [],
            $this->role !== null ? $this->roleHolderIds() : [],
        ));
    }

    /** Address books owned by visible users. @return array<int,int> */
    public function addressBookIds(): array
    {
        return $this->memo['ab'] ??= DB::table('address_books')
            ->whereIn('owner_user_id', $this->visibleUserIds() ?: [0])
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function ownsDevice(int $deviceId): bool
    {
        return in_array($deviceId, $this->deviceIds(), true);
    }

    public function ownsRustdeskId(string $peerId): bool
    {
        return $peerId !== '' && DB::table('devices')
            ->whereIn('device_group_id', $this->deviceGroupIds() ?: [0])
            ->whereNull('deleted_at')
            ->where('status', 'active')
            ->where('rustdesk_id', $peerId)
            ->exists();
    }
}
