<?php

// Modified by GIA Consulting: GIA RD multi-tenancy (client admins), phase 1.

namespace App\Services\Tenants;

use App\Livewire;
use Livewire\Component;
use Livewire\Features\SupportEvents\SupportEvents;

/**
 * The Livewire half of the client-admin allowlist (docs/gia/TENANTS.md).
 *
 * /livewire/update is one route for every component, so the route allowlist
 * alone cannot tell "filter the device list" from "save SMTP settings". For a
 * client-admin request (TenantContext active) this guard, registered with
 * Livewire's `before` hooks so it runs ahead of every feature hook:
 *
 *  - refuses to mount or hydrate any component class not in COMPONENTS
 *    (components in SILENT render as an empty div instead, so an allowed page
 *    that embeds them still loads);
 *  - refuses any method call (including event-listener dispatches) not listed
 *    for that component, and runs the per-method validator first, which can
 *    refuse (403) or clamp the component's state into the tenant;
 *  - refuses updates to properties that carry an identity (device id, user
 *    being edited, ...), which only the component's own methods may set.
 *
 * Data access inside allowed calls is additionally scoped by TenantScopes and
 * every write checked by TenantWriteGuard.
 */
final class LivewireGuard
{
    /** Framework round-trips allowed on every allowlisted component. */
    private const COMMON = ['$refresh', '$commit', '__lazyLoad', '__lazyLoadIsland', 'setPage', 'gotoPage', 'nextPage', 'previousPage', 'resetPage'];

    /** Rendered as an empty element for a client admin (embedded in an allowed page, but global). */
    public const SILENT = [
        Livewire\InvitationManager::class,
        Livewire\SetupWizard::class,
    ];

    /**
     * component class => [allowed methods, locked properties].
     *
     * @var array<class-string,array{0: array<int,string>, 1: array<int,string>}>
     */
    public const COMPONENTS = [
        Livewire\DeviceList::class => [[
            'sortBy', 'selectSort', 'resetColumns', 'filterByChip', 'openPending', 'resetFilters', 'clearSelection', 'selectPage',
            'confirmDeleteSelected', 'confirmDelete', 'performDelete', 'bulkDelete', 'deleteDevice', 'cancelDelete', 'setIncomingOnly',
            'openGroupPicker', 'closeGroupPicker', 'moveSelectedToGroup', 'openAbPicker', 'closeAbPicker', 'addSelectedToBook',
            'create', 'edit', 'save', 'closeModal', 'approveDevice', 'rejectDevice', 'restoreDevice', 'forceDeleteDevice', 'exportCsv',
        ], ['editingId']],
        Livewire\DeviceDetail::class => [[
            'setTab', 'openNote', 'startShare', 'editNote', 'saveNote', 'cancelNote', 'releaseId', 'editDevice', 'edit', 'save', 'closeModal',
            'confirmDelete', 'cancelDelete', 'performDelete', 'confirmDeleteTwin', 'dismissDuplicate', 'openAbPicker', 'closeAbPicker',
            'addToBook', 'removeFromBook',
        ], ['deviceId', 'editingId']],
        Livewire\DeviceShares::class => [['startCreate', 'cancelCreate', 'create', 'dismissLink', 'revoke'], ['deviceId']],
        Livewire\UserList::class => [[
            'resetFilters', 'create', 'edit', 'save', 'toggleActive', 'approveSso', 'resetTwoFactor', 'forceLogout', 'deleteUser',
            'openAssign', 'saveAssign', 'closeAssign', 'closeModal',
        ], ['editing', 'assignUserId', 'is_admin', 'role_id']],
        Livewire\UserDetail::class => [[], ['userId']],
        Livewire\GroupList::class => [['setTab', 'closeModal'], ['editing']],
        Livewire\AddressBookManager::class => [[
            'setTab', 'selectBook', 'closeModal', 'openNewBook', 'openRenameBook', 'openAddTag', 'openAddEntry', 'openEditEntry',
            'openAddRule', 'createBook', 'renameBook', 'deleteBook', 'addTag', 'deleteTag', 'saveEntry', 'deleteEntry', 'addRule',
            'updateRulePermission', 'deleteRule',
        ], []],
        Livewire\ConnectionLog::class => [['resetFilters', 'export'], []],
        Livewire\FileTransferLog::class => [['resetFilters', 'export'], []],
        Livewire\AlarmLogList::class => [['resetFilters', 'export'], []],
        Livewire\LoginLogList::class => [['resetFilters', 'export'], []],
        Livewire\ConsoleAuditList::class => [['resetFilters', 'export'], []],
        Livewire\AccountProfile::class => [['saveProfile', 'updatePassword'], []],
        Livewire\TwoFactorSettings::class => [['startSetup', 'cancelSetup', 'confirmSetup', 'regenerateRecoveryCodes', 'disable', 'dismissRecoveryCodes'], []],
        Livewire\ActiveSessions::class => [['disconnect'], []],
        Livewire\LiveStats::class => [[], []],
        Livewire\Mgmt\DeviceManage::class => [[
            'setPanel', 'quick', 'openModal', 'closeModal', 'submitModal', 'queryLogs', 'askKill', 'askService', 'runConfirmed',
            'runSavedScript', 'runAdhoc', 'pushFile', 'pullFile', 'installPackage', 'uninstallPackage', 'uninstallManual', 'pkgmgr',
            'toggleJob', 'cancelJob', 'confirmStepUp', 'cancelStepUp',
        ], ['deviceId']],
        Livewire\Mgmt\FleetActions::class => [['rowAction', 'bulkAction', 'close', 'submit', 'confirmStepUp', 'cancelStepUp'], ['ids']],
        Livewire\Mgmt\Jobs::class => [[], []],
        Livewire\Mgmt\Packages::class => [['openDeploy', 'closeDeploy', 'deploy', 'confirmStepUp', 'cancelStepUp'], []],
        Livewire\Mgmt\Scripts::class => [['view'], []],
    ];

    public static function register(): void
    {
        \Livewire\before('pre-mount', function ($name, $params, $key, $parent, $returnEarly) {
            if (! TenantContext::get()->active()) {
                return;
            }
            $class = self::classFor($name);
            if (in_array($class, self::SILENT, true)) {
                $returnEarly('<div></div>');

                return;
            }
            self::allowedClass($class);
        });

        \Livewire\before('mount', function ($component, $params) {
            if (TenantContext::get()->active()) {
                self::allowedClass($component::class);
                self::checkIdentity($component::class, (array) $params);
            }
        });

        \Livewire\before('snapshot-verified', function ($snapshot) {
            if (TenantContext::get()->active()) {
                self::allowedClass(self::classFor((string) ($snapshot['memo']['name'] ?? '')));
            }
        });

        \Livewire\before('hydrate', function ($component) {
            if (TenantContext::get()->active()) {
                self::allowedClass($component::class);
            }
        });

        \Livewire\before('update', function ($component, $path, $value) {
            if (! TenantContext::get()->active()) {
                return;
            }
            $property = explode('.', (string) $path)[0];
            self::allowedClass($component::class);
            if (in_array($property, self::COMPONENTS[$component::class][1], true)) {
                self::deny();
            }
        });

        \Livewire\before('call', function ($component, $method, $params) {
            if (! TenantContext::get()->active()) {
                return;
            }
            $class = $component::class;
            self::allowedClass($class);
            if ($method === '__dispatch') {
                try {
                    $method = SupportEvents::getListenerMethodName($component, (string) ($params[0] ?? ''));
                } catch (\Throwable) {
                    self::deny();
                }
                $params = array_values((array) ($params[1] ?? []));
            }
            if (in_array($method, self::COMMON, true)) {
                return;
            }
            if (! in_array($method, self::COMPONENTS[$class][0], true)) {
                self::deny();
            }
            TenantPolicy::beforeCall($component, (string) $method, (array) $params);
        });
    }

    /** Identity parameters of mounted components must name tenant rows. */
    private static function checkIdentity(string $class, array $params): void
    {
        $ctx = TenantContext::get();
        $deviceId = $params['deviceId'] ?? null;
        if ($deviceId !== null && in_array($class, [Livewire\DeviceDetail::class, Livewire\DeviceShares::class, Livewire\Mgmt\DeviceManage::class], true)) {
            $ctx->ownsDevice((int) $deviceId) || abort(404);
        }
        $userId = $params['userId'] ?? null;
        if ($userId !== null && $class === Livewire\UserDetail::class) {
            in_array((int) $userId, $ctx->visibleUserIds(), true) || abort(404);
        }
    }

    private static function allowedClass(?string $class): void
    {
        if ($class === null || ! array_key_exists($class, self::COMPONENTS)) {
            self::deny();
        }
    }

    private static function classFor(string $name): ?string
    {
        if ($name === '') {
            return null;
        }
        if (class_exists($name) && is_subclass_of($name, Component::class)) {
            return $name;
        }
        try {
            return app('livewire')->new($name)::class;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function deny(): never
    {
        abort(403, __('gia_tenants.denied'));
    }

    /** Exposed for the Tenants test-suite: every user-reachable class is classified. */
    public static function classified(string $class): bool
    {
        return array_key_exists($class, self::COMPONENTS) || in_array($class, self::SILENT, true);
    }

}
