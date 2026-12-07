<?php

// Modified by GIA Consulting: GIA RD multi-tenancy (client admins), phase 1.

namespace App\Services\Tenants;

use App\Models\AddressBook;
use App\Models\AddressBookEntry;
use App\Models\AddressBookRule;
use App\Models\AlarmLog;
use App\Models\ApiToken;
use App\Models\AuditConnection;
use App\Models\AuditFileTransfer;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DeviceShare;
use App\Models\GiaTenant;
use App\Models\Invitation;
use App\Models\LoginLog;
use App\Models\MgmtAlertEvent;
use App\Models\MgmtAlertRule;
use App\Models\MgmtAlertState;
use App\Models\MgmtDeviceToken;
use App\Models\MgmtFile;
use App\Models\MgmtJob;
use App\Models\MgmtJobBatch;
use App\Models\MgmtSchedule;
use App\Models\MgmtTelemetryHistory;
use App\Models\MgmtTelemetryLatest;
use App\Models\MgmtUpload;
use App\Models\Role;
use App\Models\Tag;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Eloquent global scopes for client-admin requests (docs/gia/TENANTS.md).
 *
 * Every scope is a no-op unless TenantContext is active, i.e. unless the
 * current HTTP request is a client-admin session. Then every query through
 * these models, from upstream screens or ours, only ever sees the tenant's
 * rows: a guessed id from another tenant is simply "not found".
 *
 * Models that are pure global configuration a client admin must never list
 * (roles, API tokens, invitations, schedules, alert rules) are scoped to
 * nothing. Settings models are NOT scoped: the app reads them to behave; they
 * are kept out of reach by the route and Livewire allowlists instead.
 */
final class TenantScopes
{
    public const NAME = 'gia_tenant';

    public static function register(): void
    {
        $ctx = fn (): ?TenantContext => TenantContext::get()->active() ? TenantContext::get() : null;
        $in = function (Builder $q, string $column, array $ids): void {
            $q->whereIn($q->getModel()->qualifyColumn($column), $ids ?: [0]);
        };

        self::scope(Device::class, function (Builder $q) use ($ctx, $in) {
            if ($c = $ctx()) {
                $in($q, 'device_group_id', $c->deviceGroupIds());
            }
        });
        self::scope(DeviceGroup::class, function (Builder $q) use ($ctx, $in) {
            if ($c = $ctx()) {
                $in($q, 'id', $c->deviceGroupIds());
            }
        });
        self::scope(UserGroup::class, function (Builder $q) use ($ctx, $in) {
            if ($c = $ctx()) {
                $in($q, 'id', $c->userGroupIds());
            }
        });
        self::scope(User::class, function (Builder $q) use ($ctx, $in) {
            if ($c = $ctx()) {
                $in($q, 'id', $c->visibleUserIds());
            }
        });
        self::scope(GiaTenant::class, function (Builder $q) use ($ctx, $in) {
            if ($c = $ctx()) {
                $in($q, 'id', [(int) $c->tenant()?->id]);
            }
        });

        // Address books of tenant users, and everything inside them.
        self::scope(AddressBook::class, function (Builder $q) use ($ctx, $in) {
            if ($c = $ctx()) {
                $in($q, 'owner_user_id', $c->visibleUserIds());
            }
        });
        foreach ([AddressBookEntry::class, Tag::class, AddressBookRule::class] as $model) {
            self::scope($model, function (Builder $q) use ($ctx, $in) {
                if ($c = $ctx()) {
                    $in($q, 'address_book_id', $c->addressBookIds());
                }
            });
        }

        // Logs: connection/file/alarm by device, login and console audit by user.
        foreach ([AuditConnection::class, AuditFileTransfer::class, AlarmLog::class] as $model) {
            self::scope($model, function (Builder $q) use ($ctx) {
                if ($c = $ctx()) {
                    $q->whereIn($q->getModel()->qualifyColumn('rustdesk_id'), $c->rustdeskIds() ?: ['']);
                }
            });
        }
        foreach ([LoginLog::class, ConsoleAudit::class] as $model) {
            self::scope($model, function (Builder $q) use ($ctx, $in) {
                if ($c = $ctx()) {
                    $in($q, 'user_id', $c->visibleUserIds());
                }
            });
        }

        // Per-device rows.
        foreach ([DeviceShare::class, MgmtJob::class, MgmtFile::class, MgmtTelemetryLatest::class,
            MgmtTelemetryHistory::class, MgmtAlertEvent::class, MgmtAlertState::class, MgmtDeviceToken::class] as $model) {
            self::scope($model, function (Builder $q) use ($ctx, $in) {
                if ($c = $ctx()) {
                    $in($q, 'device_id', $c->deviceIds());
                }
            });
        }
        self::scope(MgmtJobBatch::class, function (Builder $q) use ($ctx) {
            if ($c = $ctx()) {
                $q->whereIn($q->getModel()->qualifyColumn('id'), fn ($s) => $s->select('batch_id')->from('mgmt_jobs')
                    ->whereNotNull('batch_id')->whereIn('device_id', $c->deviceIds() ?: [0]));
            }
        });
        self::scope(MgmtUpload::class, function (Builder $q) use ($ctx) {
            if ($c = $ctx()) {
                $q->where($q->getModel()->qualifyColumn('user_id'), (int) $c->actor()?->id);
            }
        });

        // Global configuration: nothing.
        foreach ([Role::class, ApiToken::class, Invitation::class, MgmtSchedule::class, MgmtAlertRule::class] as $model) {
            self::scope($model, function (Builder $q) use ($ctx) {
                if ($ctx()) {
                    $q->whereRaw('1 = 0');
                }
            });
        }
    }

    /** @param class-string<Model> $model */
    private static function scope(string $model, \Closure $scope): void
    {
        $model::addGlobalScope(self::NAME, $scope);
    }
}
