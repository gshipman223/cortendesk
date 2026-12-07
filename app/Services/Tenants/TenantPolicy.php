<?php

// Modified by GIA Consulting: GIA RD multi-tenancy (client admins), phase 1.

namespace App\Services\Tenants;

use App\Livewire;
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
    public static function beforeCall(Component $c, string $method, array $params): void
    {
        $ctx = TenantContext::get();

        match (true) {
            $c instanceof Livewire\UserList => self::userList($c, $method, $params, $ctx),
            $c instanceof Livewire\DeviceList, $c instanceof Livewire\DeviceDetail => self::devices($c, $method, $params, $ctx),
            $c instanceof Livewire\AddressBookManager => self::addressBooks($c, $method, $ctx),
            default => null,
        };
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
                    $c->formGroupId = (int) $ctx->tenant()->root_device_group_id;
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
