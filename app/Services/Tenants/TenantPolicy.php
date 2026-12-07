<?php

// Modified by GIA Consulting: GIA RD multi-tenancy (client admins), phase 1; groups (phase 2).

namespace App\Services\Tenants;

use App\Livewire;
use App\Models\ConsoleAudit;
use App\Models\DeviceGroup;
use App\Models\UserGroup;
use Livewire\Component;

/**
 * Per-method checks run by LivewireGuard before an allowlisted method of an
 * allowlisted component executes in a client-admin request. Each either
 * refuses (403/404) or clamps the component's posted state into the tenant;
 * the upstream method then runs unchanged.
 *
 * Escalation rules (docs/gia/TENANTS.md): a client admin can never act on a
 * user outside its tenant, a super-admin, any client admin (itself included),
 * never set is_admin / role_id / tenant fields, never move a device or user
 * outside the tenant's groups, never share an address book outside the tenant.
 */
final class TenantPolicy
{
    public static function beforeCall(Component $c, string $method, array $params, ?callable $returnEarly = null): void
    {
        $ctx = TenantContext::get();

        match (true) {
            $c instanceof Livewire\UserList => self::userList($c, $method, $params, $ctx),
            $c instanceof Livewire\DeviceList, $c instanceof Livewire\DeviceDetail => self::devices($c, $method, $params, $ctx),
            $c instanceof Livewire\AddressBookManager => self::addressBooks($c, $method, $ctx),
            $c instanceof Livewire\GroupList => self::groupList($c, $method, $params, $ctx, $returnEarly),
            default => null,
        };
    }

    /**
     * Phase 2: upstream GroupList in a tenant session. Creating and deleting
     * go through TenantGroups (ownership row in the same transaction; members
     * move to the parent) and the upstream method is skipped; editing clamps
     * the grants to the tenant and runs upstream.
     */
    private static function groupList(Livewire\GroupList $c, string $method, array $params, TenantContext $ctx, ?callable $returnEarly): void
    {
        $kind = fn (string $type) => $type === 'users' ? 'user' : 'device';

        switch ($method) {
            case 'edit':
                $k = $kind((string) ($params[0] ?? ''));
                in_array((int) ($params[1] ?? 0), TenantGroups::reachable($ctx, $k), true) || abort(404);
                break;
            case 'deleteGroup':
                $returnEarly !== null || abort(403);
                TenantGroups::delete($kind((string) ($params[0] ?? '')), (int) ($params[1] ?? 0));
                $returnEarly(null);
                break;
            case 'save':
                $returnEarly !== null || abort(403);
                $k = $kind($c->modalType);
                $c->device_group_ids = array_values(array_intersect(array_map('intval', $c->device_group_ids), $ctx->deviceGroupIds()));
                $c->accessor_group_ids = array_values(array_intersect(array_map('intval', $c->accessor_group_ids), $ctx->userGroupIds()));
                if ($c->editing !== null) {
                    // Rename/note/grants of an existing group: upstream save, on tenant rows only.
                    in_array((int) $c->editing, TenantGroups::reachable($ctx, $k), true) || abort(404);
                    $tenant = $ctx->tenant();
                    $root = (int) ($k === 'user' ? $tenant->root_user_group_id : $tenant->root_device_group_id);
                    $current = $k === 'user' ? UserGroup::find($c->editing) : DeviceGroup::find($c->editing);
                    if ((int) $c->editing === $root && $current !== null && trim($c->name) !== $current->name) {
                        abort(409, __('gia_tenants.root_group_locked'));
                    }
                    break;
                }
                // Create: as a sub-group of the root (or of a role holder's scope); the tree page offers any parent.
                $validated = $c->validate(['name' => ['required', 'string', 'max:255'], 'note' => ['nullable', 'string', 'max:500']]);
                $parent = $k === 'user' ? (int) $ctx->tenant()->root_user_group_id : $ctx->defaultDeviceGroupId();
                $id = TenantGroups::create($k, $parent, (string) $validated['name'], $validated['note'] ?? null);
                if ($k === 'user') {
                    UserGroup::findOrFail($id)->deviceGroups()->sync($c->device_group_ids);
                    UserGroup::findOrFail($id)->syncAccessorUserGroups(array_values(array_diff($c->accessor_group_ids, [$id])));
                } else {
                    DeviceGroup::findOrFail($id)->syncAccessorUserGroups($c->accessor_group_ids);
                }
                ConsoleAudit::record('group.create', 'Created '.($k === 'user' ? 'user' : 'device').' group '.$validated['name'], 'group', (string) $validated['name']);
                $c->closeModal();
                $returnEarly(null);
                break;
        }
    }

    private static function userList(Livewire\UserList $c, string $method, array $params, TenantContext $ctx): void
    {
        $editable = fn (mixed $id) => in_array((int) $id, $ctx->editableUserIds(), true) || abort(403, __('gia_tenants.denied_user'));

        switch ($method) {
            case 'edit':
            case 'toggleActive':
            case 'approveSso':
            case 'resetTwoFactor':
            case 'forceLogout':
            case 'deleteUser':
            case 'openAssign':
                $editable($params[0] ?? 0);
                break;
            case 'saveAssign':
                $editable($c->assignUserId);
                $c->assignDeviceIds = array_values(array_intersect(array_map('intval', $c->assignDeviceIds), $ctx->deviceIds()));
                break;
            case 'save':
                if ($c->editing !== null) {
                    $editable($c->editing);
                }
                // Never an administrator, never an upstream role, always inside the tenant.
                $c->is_admin = false;
                $c->role_id = null;
                $groups = array_values(array_intersect(array_map('intval', $c->user_group_ids), $ctx->userGroupIds()));
                $c->user_group_ids = $groups !== [] ? $groups : [(int) $ctx->tenant()->root_user_group_id];
                $c->device_group_ids = array_values(array_intersect(array_map('intval', $c->device_group_ids), $ctx->deviceGroupIds()));
                break;
        }
    }

    private static function devices(Component $c, string $method, array $params, TenantContext $ctx): void
    {
        $ownDevice = fn (mixed $id) => $ctx->ownsDevice((int) $id) || abort(404);

        switch ($method) {
            case 'moveSelectedToGroup':
                // "No group" or another tenant's group would take the devices out of the tenant.
                in_array((int) $c->moveGroupId, $ctx->deviceGroupIds(), true) || abort(403, __('gia_tenants.denied_group'));
                break;
            case 'save': // EditsDevices::save (create or edit)
                if ((int) $c->formGroupId === 0) {
                    $c->formGroupId = $ctx->defaultDeviceGroupId(); // tenant root, or a role holder's scope
                }
                in_array((int) $c->formGroupId, $ctx->deviceGroupIds(), true) || abort(403, __('gia_tenants.denied_group'));
                if ((int) $c->formUserId !== 0) {
                    in_array((int) $c->formUserId, $ctx->visibleUserIds(), true) || abort(403, __('gia_tenants.denied_user'));
                }
                $c->formStrategyId = 0; // strategies are global (admin-only upstream as well)
                break;
            case 'edit':
            case 'confirmDelete':
            case 'deleteDevice':
            case 'approveDevice':
            case 'rejectDevice':
            case 'restoreDevice':
            case 'forceDeleteDevice':
            case 'confirmDeleteTwin':
            case 'dismissDuplicate':
                if (isset($params[0])) {
                    $ownDevice($params[0]);
                }
                break;
        }
    }

    private static function addressBooks(Livewire\AddressBookManager $c, string $method, TenantContext $ctx): void
    {
        if ($method !== 'addRule') {
            return;
        }
        $ok = match ($c->ruleSubjectType) {
            'user' => in_array((int) $c->ruleSubjectId, $ctx->visibleUserIds(), true),
            'group' => in_array((int) $c->ruleSubjectId, $ctx->userGroupIds(), true),
            default => false, // "everyone" means every user of every tenant
        };
        $ok || abort(403, __('gia_tenants.denied_share'));
    }
}
