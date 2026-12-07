<?php

// Modified by GIA Consulting: GIA RD multi-tenancy (client admins), phase 1.

namespace App\Services\Tenants;

use App\Models\GiaTenant;
use App\Models\User;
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
     * API tokens. Groups are read-only in phase 1.
     */
    public const LEVELS = [
        'device' => 'rw',
        'user' => 'rw',
        'group' => 'r',
        'address_book' => 'rw',
        'audit' => 'rw',
        'strategy' => 'none',
        'setting' => 'none',
        'token' => 'none',
    ];

    /** @var array<int,?int> user id => tenant id of which they are client admin */
    private array $adminOf = [];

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

    /** Hook for User::consoleAllows()/consoleLevel(): the computed level, or null for everyone else. */
    public static function levelFor(User $user, string $resource): ?string
    {
        if (self::get()->adminTenantId($user) === null) {
            return null;
        }

        return self::LEVELS[$resource] ?? 'none';
    }

    /** Hook for User::accessibleDeviceGroupIds(): exactly the tenant's groups, or null for everyone else. */
    public static function deviceGroupIdsFor(User $user): ?array
    {
        $tenantId = self::get()->adminTenantId($user);
        if ($tenantId === null) {
            return null;
        }

        return DB::table('gia_tenant_device_groups')->where('tenant_id', $tenantId)
            ->pluck('device_group_id')->map(fn ($id) => (int) $id)->all();
    }

    // --------------------------------------------------------- activation --

    public function activate(User $actor, int $tenantId): void
    {
        $this->actor = $actor;
        $this->tenant = GiaTenant::query()->findOrFail($tenantId);
        $this->memo = [];
        $this->createdUserIds = [];
    }

    public function deactivate(): void
    {
        $this->actor = null;
        $this->tenant = null;
        $this->memo = [];
        $this->createdUserIds = [];
        $this->adminOf = [];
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

    /** @return array<int,int> */
    public function deviceGroupIds(): array
    {
        return $this->memo['dg'] ??= DB::table('gia_tenant_device_groups')
            ->where('tenant_id', $this->tenant?->id ?? 0)
            ->pluck('device_group_id')->map(fn ($id) => (int) $id)->all();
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

    /** Users a client admin may create/edit/disable/delete: members only (never itself or any client admin). @return array<int,int> */
    public function editableUserIds(): array
    {
        return $this->memo['edit'] ??= array_values(array_diff(
            $this->memberUserIds(),
            $this->allClientAdminIds(),
            $this->actor ? [(int) $this->actor->id] : [],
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
