<?php

// Modified by GIA Consulting: GIA RD multi-tenancy phase 3, tenant custom roles (client admins only).

namespace App\Livewire;

use App\Models\User;
use App\Services\Mgmt\Access;
use App\Services\Tenants\TenantContext;
use App\Services\Tenants\TenantGroups;
use App\Services\Tenants\TenantRoles;
use App\Support\Permissions;
use InvalidArgumentException;
use Livewire\Component;

/**
 * A client admin's custom roles for its tenant: define them (capped at its
 * own rights), assign them to tenant members with an optional device-group
 * subtree scope, unassign, delete unused ones. All rules live in
 * TenantRoles; role holders never reach this component (LivewireGuard).
 */
class GiaTenantRoles extends Component
{
    public bool $showRole = false;

    public ?int $editing = null;

    public string $name = '';

    public string $description = '';

    /** @var array<string,string> */
    public array $console = [];

    /** @var array<string,string> */
    public array $mgmt = [];

    public bool $showAssign = false;

    public int $assignUserId = 0;

    public int $assignRoleId = 0;

    public int $assignScope = 0;

    public string $flash = '';

    public string $error = '';

    public function mount(): void
    {
        TenantRoles::requireClientAdmin();
    }

    public function startCreate(): void
    {
        $this->closeForm();
        $this->console = array_fill_keys(Permissions::CONSOLE_RESOURCES, 'none');
        $this->mgmt = array_fill_keys(Access::RESOURCES, 'none');
        $this->showRole = true;
    }

    public function startEdit(int $id): void
    {
        $this->closeForm();
        $role = TenantRoles::list()->firstWhere('id', $id) ?? abort(404);
        $this->editing = (int) $role->id;
        $this->name = $role->name;
        $this->description = (string) $role->description;
        $this->console = $role->console;
        $this->mgmt = $role->mgmt;
        $this->showRole = true;
    }

    public function saveRole(): void
    {
        $this->attempt(function () {
            TenantRoles::save($this->editing, $this->name, $this->description, $this->console, $this->mgmt);
            $this->closeForm();
            $this->flash = __('gia_tenants.saved');
        });
    }

    public function deleteRole(int $id): void
    {
        $this->attempt(function () use ($id) {
            TenantRoles::delete($id);
            $this->flash = __('gia_tenants.role_deleted');
        });
    }

    public function startAssign(int $userId = 0): void
    {
        $this->closeForm();
        $this->assignUserId = $userId;
        $a = TenantRoles::assignments()[$userId] ?? null;
        $this->assignRoleId = (int) ($a->role_id ?? 0);
        $this->assignScope = (int) ($a->scope_device_group_id ?? 0);
        $this->showAssign = true;
    }

    public function saveAssign(): void
    {
        $this->attempt(function () {
            $this->assignRoleId > 0 || throw new InvalidArgumentException(__('gia_tenants.err_pick_role'));
            TenantRoles::assign($this->assignUserId, $this->assignRoleId, $this->assignScope ?: null);
            $this->closeForm();
            $this->flash = __('gia_tenants.saved');
        });
    }

    public function unassign(int $userId): void
    {
        TenantRoles::unassign($userId);
        $this->flash = __('gia_tenants.saved');
    }

    public function closeForm(): void
    {
        $this->reset('showRole', 'editing', 'name', 'description', 'console', 'mgmt', 'showAssign', 'assignUserId', 'assignRoleId', 'assignScope', 'error');
    }

    private function attempt(callable $fn): void
    {
        $this->error = '';
        try {
            $fn();
        } catch (InvalidArgumentException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function render()
    {
        $ctx = TenantRoles::requireClientAdmin();
        $caps = [];
        foreach (Permissions::CONSOLE_RESOURCES as $r) {
            $cap = in_array($r, TenantContext::ROLE_FORBIDDEN, true) ? 'none' : (TenantContext::LEVELS[$r] ?? 'none');
            $caps[$r] = array_values(array_filter(Permissions::LEVELS, fn ($l) => Permissions::rank($l) <= Permissions::rank($cap)));
        }

        return view('livewire.gia-tenant-roles', [
            'roles' => TenantRoles::list(),
            'assignments' => TenantRoles::assignments(),
            'members' => User::query()->whereIn('id', $ctx->editableUserIds() ?: [0])->orderBy('username')->get(['id', 'username', 'name']),
            'groups' => TenantGroups::flatTree($ctx->tenant(), 'device'),
            'caps' => $caps,
            'levelLabels' => Permissions::levelLabels(),
            'resourceLabels' => Permissions::resourceLabels(),
            'mgmtLevels' => Access::LEVELS,
        ]);
    }
}
