<?php

// Modified by GIA Consulting: GIA RD remote management, console-audit action labels.

namespace App\Services\Mgmt;

/**
 * Every ConsoleAudit action the management code records, for the upstream
 * audit-log filter (spread into App\Livewire\ConsoleAuditList::ACTIONS by a
 * two-line upstream edit, see docs/gia/UPSTREAM-EDITS.md). Upstream's
 * ConsoleAuditTest fails if code records an action missing from that list.
 */
final class AuditActions
{
    public const AREA = ['mgmt' => 'Remote management', 'tenant' => 'Tenants'];

    public const ACTIONS = [
        'mgmt.job.create' => 'Management job created',
        'mgmt.job.cancel' => 'Management job cancelled',
        'mgmt.batch.create' => 'Management batch created',
        'mgmt.enroll' => 'Device enrolled for management',
        'mgmt.token.reset' => 'Management token reset',
        'mgmt.security' => 'Management security event',
        'mgmt.kill_switch' => 'Management paused or resumed',
        'mgmt.settings' => 'Management settings changed',
        'mgmt.permissions' => 'Management permissions changed',
        'mgmt.script.save' => 'Script saved',
        'mgmt.script.delete' => 'Script deleted',
        'mgmt.package.upload' => 'Package uploaded',
        'mgmt.package.delete' => 'Package deleted',
        'mgmt.catalog.add' => 'Catalogue entry added',
        'mgmt.catalog.delete' => 'Catalogue entry removed',
        'mgmt.alert_rule.save' => 'Alert rule saved',
        'mgmt.alert_rule.delete' => 'Alert rule deleted',
        'mgmt.alert_rule.test' => 'Alert test mail sent',
        'mgmt.schedule.save' => 'Scheduled job saved',
        'mgmt.schedule.delete' => 'Scheduled job deleted',
        'mgmt.schedule.run' => 'Scheduled job run',
        'mgmt.schedule.skip' => 'Scheduled job skipped',
        'mgmt.local_account' => 'Local account action',
        // GIA RD multi-tenancy (docs/gia/TENANTS.md)
        'tenant.create' => 'Tenant created',
        'tenant.rename' => 'Tenant renamed',
        'tenant.admin-appoint' => 'Client admin appointed',
        'tenant.admin-remove' => 'Client admin removed',
        'tenant.group-create' => 'Tenant sub-group created',
        'tenant.group-update' => 'Tenant sub-group renamed',
        'tenant.group-move' => 'Tenant sub-group moved',
        'tenant.group-delete' => 'Tenant sub-group deleted',
        'tenant.device-move' => 'Tenant device moved',
        'tenant.user-move' => 'Tenant user moved',
        'tenant.role-save' => 'Tenant role saved',
        'tenant.role-delete' => 'Tenant role deleted',
        'tenant.role-assign' => 'Tenant role assigned',
        'tenant.role-unassign' => 'Tenant role removed',
    ];
}
