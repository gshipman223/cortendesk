<?php

// Modified by GIA Consulting: GIA RD multi-tenancy (client admins), phase 1; groups (phase 2), role holders (phase 3).

namespace App\Services\Tenants;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Last line of defence for client-admin requests: every INSERT, UPDATE and
 * DELETE the request sends to the database is checked BEFORE it executes
 * (Connection::beforeExecuting), whatever code path produced it — upstream
 * Livewire component, model event, query builder or raw statement.
 *
 *  - Tables not in POLICY are refused outright (fail closed): settings,
 *    roles, tokens, strategies, groups, grants, mgmt libraries/settings, ...
 *  - For checked tables the new values (INSERT columns, UPDATE SET values)
 *    must stay inside the tenant, and the rows an UPDATE/DELETE would touch
 *    are selected first with the statement's own WHERE and must all belong to
 *    the tenant.
 *  - A statement it cannot parse on a checked table is refused.
 *
 * Phase 2: tenant groups and grants are writable, but a device_groups /
 * user_groups INSERT is refused unless TenantGroups armed a one-shot permit
 * in the same transaction that writes the ownership row; root groups cannot
 * be renamed or deleted; a group with sub-groups or members cannot be deleted.
 *
 * Phase 3: for a tenant-role holder every checked table also needs the
 * role's (clamped) level for its area (AREAS), except writes to its own
 * account rows.
 *
 * Inactive (no-op) for super-admins, ordinary users, the CLI and the agent API.
 */
final class TenantWriteGuard
{
    /** Tables written freely (framework bookkeeping). */
    private const FREE = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'device_share_sessions', 'mgmt_job_batches'];

    /**
     * Checked tables => allowed verbs. Row/value checks are in check().
     */
    private const POLICY = [
        'users' => ['insert', 'update', 'delete'],
        'user_group_user' => ['insert', 'delete'],
        'device_group_user' => ['insert', 'delete'],
        'devices' => ['insert', 'update', 'delete'],
        'address_books' => ['insert', 'update', 'delete'],
        'address_book_entries' => ['insert', 'update', 'delete'],
        'tags' => ['insert', 'update', 'delete'],
        'address_book_rules' => ['insert', 'update', 'delete'],
        'console_audits' => ['insert'],
        'client_tokens' => ['delete'],
        'trusted_devices' => ['insert', 'update', 'delete'],
        'two_factor_recovery_codes' => ['insert', 'update', 'delete'],
        'device_shares' => ['insert', 'update', 'delete'],
        'device_duplicate_dismissals' => ['insert', 'delete'],
        'audit_connections' => ['update'],
        'mgmt_jobs' => ['insert', 'update'],
        'mgmt_files' => ['insert', 'update', 'delete'],
        'mgmt_uploads' => ['insert', 'update', 'delete'],
        // phase 2: the tenant's own groups and the grants between them
        'device_groups' => ['insert', 'update', 'delete'],
        'user_groups' => ['insert', 'update', 'delete'],
        'device_group_user_group' => ['insert', 'delete'],
        'group_accesses' => ['insert', 'delete'],
    ];

    /**
     * Console area (any of) a tenant-role holder needs at rw to write a table.
     * Tables not listed are governed elsewhere (own account rows; mgmt rows by
     * Mgmt\Access, which is role-capped).
     */
    private const AREAS = [
        'users' => ['user'],
        'user_group_user' => ['user', 'group'],
        'device_group_user' => ['user'],
        'device_group_user_group' => ['group'],
        'group_accesses' => ['group'],
        'device_groups' => ['group'],
        'user_groups' => ['group'],
        'devices' => ['device'],
        'device_shares' => ['device'],
        'device_duplicate_dismissals' => ['device'],
        'address_books' => ['address_book'],
        'address_book_entries' => ['address_book'],
        'tags' => ['address_book'],
        'address_book_rules' => ['address_book'],
        'audit_connections' => ['audit'],
        'client_tokens' => ['user'],
    ];

    /** For these tables a role holder without the area may still write rows of its own account. */
    private const OWN_ROWS = ['users', 'client_tokens'];

    /** The only columns a tenant session may set on a group row. */
    private const GROUP_COLUMNS = ['name', 'note', 'created_at', 'updated_at'];

    private bool $busy = false;

    public static function register(): void
    {
        $guard = new self;
        DB::beforeExecuting(function (string $query, array $bindings, Connection $connection) use ($guard) {
            $guard->inspect($query, $bindings, $connection);
        });
    }

    public function inspect(string $query, array $bindings, Connection $connection): void
    {
        $ctx = TenantContext::get();
        if ($this->busy || ! $ctx->active()) {
            return;
        }
        $sql = ltrim($query);
        $verb = strtolower(strtok($sql, " \t\n(") ?: '');
        if (in_array($verb, ['select', 'show', 'explain', 'describe', 'set', 'savepoint', 'release', 'rollback', 'commit', 'begin', 'start'], true)) {
            return;
        }

        $this->busy = true;
        try {
            $this->checkWrite($verb, $sql, array_values($bindings), $connection, $ctx);
        } finally {
            $this->busy = false;
        }
        $ctx->flush();
    }

    private function checkWrite(string $verb, string $sql, array $bindings, Connection $connection, TenantContext $ctx): void
    {
        $table = match ($verb) {
            'insert' => self::match('/^insert\s+(?:ignore\s+)?into\s+[`"]?(\w+)[`"]?/i', $sql),
            'update' => self::match('/^update\s+[`"]?(\w+)[`"]?\s+set\s/i', $sql),
            'delete' => self::match('/^delete\s+from\s+[`"]?(\w+)[`"]?/i', $sql),
            default => null,
        };
        if ($table === null) {
            self::deny("unsupported statement ($verb)");
        }
        if (in_array($table, self::FREE, true)) {
            return;
        }
        if (! in_array($verb, self::POLICY[$table] ?? [], true)) {
            self::deny("$verb on $table");
        }

        // Phase 3: a role holder needs its role's area at rw (own account rows aside).
        $ownOnly = false;
        if ($ctx->isRoleHolder() && isset(self::AREAS[$table])) {
            $granted = false;
            foreach (self::AREAS[$table] as $area) {
                $granted = $granted || $ctx->allows($area, 'rw');
            }
            if (! $granted) {
                ($verb !== 'insert' && in_array($table, self::OWN_ROWS, true)) || self::deny("role has no rw on $table");
                $ownOnly = true;
            }
        }

        if ($verb === 'insert') {
            foreach (self::insertRows($sql, $bindings) as $row) {
                $this->checkValues($table, $row, $ctx, true);
            }

            return;
        }

        [$set, $where, $whereBindings] = $verb === 'update'
            ? self::splitUpdate($sql, $bindings)
            : self::splitDelete($sql, $bindings);
        if ($set !== []) {
            $this->checkValues($table, $set, $ctx, false);
        }
        $this->checkRows($table, $where, $whereBindings, $connection, $ctx, $verb, $set, $ownOnly);
    }

    /** New values (INSERT row or UPDATE SET) must stay inside the tenant. */
    private function checkValues(string $table, array $v, TenantContext $ctx, bool $insert): void
    {
        $actor = (int) $ctx->actor()?->id;
        $has = fn (string $c) => array_key_exists($c, $v);
        $in = fn (string $c, array $ids) => in_array((int) $v[$c], $ids, true);
        $userTargets = array_merge($ctx->editableUserIds(), [$actor]);

        switch ($table) {
            case 'users':
                if ($has('is_admin') && $v['is_admin']) {
                    self::deny('is_admin');
                }
                if ($has('role_id') && ($insert ? $v['role_id'] !== null : true)) {
                    self::deny('role_id');
                }
                break;
            case 'user_group_user':
                ($has('user_group_id') && $in('user_group_id', $ctx->userGroupIds())) || self::deny('user group outside tenant');
                ($has('user_id') && $in('user_id', $ctx->editableUserIds())) || self::deny('user outside tenant');
                break;
            case 'device_group_user':
                ($has('device_group_id') && $in('device_group_id', $ctx->deviceGroupIds())) || self::deny('device group outside tenant');
                ($has('user_id') && $in('user_id', $ctx->editableUserIds())) || self::deny('user outside tenant');
                break;
            case 'devices':
                if ($insert || $has('device_group_id')) {
                    ($has('device_group_id') && $v['device_group_id'] !== null && $in('device_group_id', $ctx->deviceGroupIds()))
                        || self::deny('device group outside tenant');
                }
                if ($has('user_id') && $v['user_id'] !== null && ! $in('user_id', $ctx->visibleUserIds())) {
                    self::deny('device owner outside tenant');
                }
                break;
            case 'address_books':
                if ($insert || $has('owner_user_id')) {
                    ($has('owner_user_id') && $in('owner_user_id', $ctx->visibleUserIds())) || self::deny('address book owner');
                }
                break;
            case 'address_book_entries':
            case 'tags':
                if ($insert || $has('address_book_id')) {
                    ($has('address_book_id') && $in('address_book_id', $ctx->addressBookIds())) || self::deny('address book');
                }
                break;
            case 'address_book_rules':
                if ($insert) {
                    ($has('address_book_id') && $in('address_book_id', $ctx->addressBookIds())) || self::deny('address book');
                    $type = (string) ($v['subject_type'] ?? '');
                    $ok = match ($type) {
                        'user' => $in('subject_id', $ctx->visibleUserIds()),
                        'group' => $in('subject_id', $ctx->userGroupIds()),
                        default => false, // "everyone" would share with every tenant
                    };
                    $ok || self::deny('sharing rule outside tenant');
                } elseif ($has('address_book_id') || $has('subject_type') || $has('subject_id')) {
                    self::deny('sharing rule subject');
                }
                break;
            case 'console_audits':
                ($has('user_id') && (int) $v['user_id'] === $actor) || self::deny('audit actor');
                break;
            case 'trusted_devices':
            case 'two_factor_recovery_codes':
                if ($insert) {
                    ($has('user_id') && (int) $v['user_id'] === $actor) || self::deny('own account only');
                } elseif ($has('user_id')) {
                    self::deny('user_id');
                }
                break;
            case 'device_shares':
            case 'mgmt_jobs':
            case 'mgmt_files':
                if ($insert || $has('device_id')) {
                    ($has('device_id') && $in('device_id', $ctx->deviceIds())) || self::deny('device outside tenant');
                }
                break;
            case 'device_duplicate_dismissals':
                foreach ($v as $col => $val) {
                    if (str_ends_with($col, 'device_id') && ! in_array((int) $val, $ctx->deviceIds(), true)) {
                        self::deny('device outside tenant');
                    }
                }
                break;
            case 'mgmt_uploads':
                if ($insert || $has('user_id')) {
                    ($has('user_id') && (int) $v['user_id'] === $actor) || self::deny('own uploads only');
                }
                break;
            case 'audit_connections':
                if ($has('rustdesk_id')) {
                    self::deny('rustdesk_id');
                }
                break;
            case 'device_groups':
            case 'user_groups':
                foreach (array_keys($v) as $col) {
                    in_array($col, self::GROUP_COLUMNS, true) || self::deny("group column $col");
                }
                // A new group row is only ever written by TenantGroups, in the
                // transaction that also writes its ownership row.
                if ($insert && ! $ctx->consumeGroupInsert($table)) {
                    self::deny('group without tenant ownership');
                }
                break;
            case 'device_group_user_group':
                ($has('device_group_id') && $in('device_group_id', $ctx->deviceGroupIds())) || self::deny('device group outside tenant');
                ($has('user_group_id') && $in('user_group_id', $ctx->userGroupIds())) || self::deny('user group outside tenant');
                break;
            case 'group_accesses':
                if (! $insert) {
                    self::deny('group access update');
                }
                $this->groupAccessInTenant((object) $v, $ctx) || self::deny('group access outside tenant');
                break;
        }
        unset($userTargets);
    }

    /** accessor and target of a group_accesses row are both the tenant's (and reachable by the actor). */
    private function groupAccessInTenant(object $r, TenantContext $ctx): bool
    {
        $accessor = match ((string) ($r->accessor_type ?? '')) {
            'user_group' => in_array((int) ($r->accessor_id ?? 0), $ctx->userGroupIds(), true),
            'user' => in_array((int) ($r->accessor_id ?? 0), $ctx->editableUserIds(), true),
            default => false,
        };
        $target = match ((string) ($r->target_type ?? '')) {
            'device_group' => in_array((int) ($r->target_id ?? 0), $ctx->deviceGroupIds(), true),
            'user_group' => in_array((int) ($r->target_id ?? 0), $ctx->userGroupIds(), true),
            default => false,
        };

        return $accessor && $target;
    }

    /** A group row the actor may rename / delete (phase 2 rules, re-checked under the statement). */
    private function groupRowOk(string $table, object $r, TenantContext $ctx, string $verb, array $set): bool
    {
        $id = (int) $r->id;
        $isUser = $table === 'user_groups';
        if (! in_array($id, $isUser ? $ctx->userGroupIds() : $ctx->deviceGroupIds(), true)) {
            return false;
        }
        $tenant = $ctx->tenant();
        $root = (int) ($isUser ? $tenant->root_user_group_id : $tenant->root_device_group_id);
        if (! $isUser && $id === (int) ($ctx->role()['scope'] ?? 0)) {
            return false; // a scoped role holder works strictly below its scope
        }
        if ($verb === 'update') {
            return $id !== $root || ! array_key_exists('name', $set);
        }
        // delete: never the root, never with sub-groups or members left
        if ($id === $root) {
            return false;
        }
        $children = TenantContext::subtree(TenantContext::tree((int) $tenant->id, $isUser ? 'user' : 'device'), $id);
        if (count($children) > 1) {
            return false;
        }

        return $isUser
            ? ! DB::table('user_group_user')->where('user_group_id', $id)->exists()
            : ! DB::table('devices')->where('device_group_id', $id)->exists();
    }

    /** The rows an UPDATE/DELETE would touch must all be the tenant's. */
    private function checkRows(string $table, string $where, array $bindings, Connection $connection, TenantContext $ctx,
        string $verb = 'update', array $set = [], bool $ownOnly = false): void
    {
        $actor = (int) $ctx->actor()?->id;
        if ($ownOnly) {
            // A role holder without the area: only rows of its own account.
            $select = 'select `'.($table === 'users' ? 'id' : 'user_id').'` as uid from `'.$table.'`'.($where !== '' ? ' '.$where : '');
            foreach ($connection->select($select, $bindings) as $row) {
                (int) $row->uid === $actor || self::deny("role may only change its own $table row");
            }

            return;
        }
        [$cols, $ok] = match ($table) {
            'users' => [['id'], fn ($r) => in_array((int) $r->id, array_merge($ctx->editableUserIds(), [$actor]), true)],
            'user_group_user' => [['user_id', 'user_group_id'], fn ($r) => in_array((int) $r->user_id, $ctx->editableUserIds(), true)
                && in_array((int) $r->user_group_id, $ctx->userGroupIds(), true)],
            'device_group_user' => [['user_id', 'device_group_id'], fn ($r) => in_array((int) $r->user_id, $ctx->editableUserIds(), true)
                && in_array((int) $r->device_group_id, $ctx->deviceGroupIds(), true)],
            'devices' => [['id'], fn ($r) => in_array((int) $r->id, $ctx->deviceIds(), true)],
            'address_books' => [['owner_user_id'], fn ($r) => in_array((int) $r->owner_user_id, $ctx->visibleUserIds(), true)],
            'address_book_entries', 'tags', 'address_book_rules' => [['address_book_id'], fn ($r) => in_array((int) $r->address_book_id, $ctx->addressBookIds(), true)],
            'client_tokens', 'trusted_devices', 'two_factor_recovery_codes' => [['user_id'], fn ($r) => in_array((int) $r->user_id, array_merge($ctx->editableUserIds(), [$actor]), true)],
            'device_shares', 'mgmt_jobs', 'mgmt_files' => [['device_id'], fn ($r) => in_array((int) $r->device_id, $ctx->deviceIds(), true)],
            'device_duplicate_dismissals' => [['*'], function ($r) use ($ctx) {
                foreach ((array) $r as $col => $val) {
                    if (str_ends_with($col, 'device_id') && ! in_array((int) $val, $ctx->deviceIds(), true)) {
                        return false;
                    }
                }

                return true;
            }],
            'mgmt_uploads' => [['user_id'], fn ($r) => (int) $r->user_id === $actor],
            'audit_connections' => [['rustdesk_id'], fn ($r) => in_array((string) $r->rustdesk_id, $ctx->rustdeskIds(), true)],
            'device_groups', 'user_groups' => [['id'], fn ($r) => $this->groupRowOk($table, $r, $ctx, $verb, $set)],
            'device_group_user_group' => [['device_group_id', 'user_group_id'], fn ($r) => in_array((int) $r->device_group_id, $ctx->deviceGroupIds(), true)
                && in_array((int) $r->user_group_id, $ctx->userGroupIds(), true)],
            'group_accesses' => [['accessor_type', 'accessor_id', 'target_type', 'target_id'], fn ($r) => $this->groupAccessInTenant($r, $ctx)],
            default => self::deny("rows of $table"),
        };

        $select = 'select '.implode(', ', array_map(fn ($c) => $c === '*' ? '*' : '`'.$c.'`', $cols))
            .' from `'.$table.'`'.($where !== '' ? ' '.$where : '');
        foreach ($connection->select($select, $bindings) as $row) {
            $ok($row) || self::deny("row of $table outside tenant");
        }
    }

    // ------------------------------------------------------------ parsing --

    /** @return array<int,array<string,mixed>> */
    private static function insertRows(string $sql, array $bindings): array
    {
        if (! preg_match('/^insert\s+(?:ignore\s+)?into\s+[`"]?\w+[`"]?\s*\(([^)]*)\)\s*values\s*(.+?)(\s+on\s+duplicate\s+key\s+update\s.*)?$/is', $sql, $m)) {
            self::deny('unparsed insert');
        }
        $cols = array_map(fn ($c) => trim($c, " `\""), explode(',', $m[1]));
        $values = preg_replace('/\s+/', '', $m[2]);
        // Only plain placeholders are accepted: (?,?,...),(?,?,...)
        $tuple = '\('.implode(',', array_fill(0, count($cols), '\?')).'\)';
        if (! preg_match('/^'.$tuple.'(,'.$tuple.')*$/', $values)) {
            self::deny('unparsed insert values');
        }
        $rows = [];
        foreach (array_chunk(array_slice($bindings, 0, substr_count($values, '?')), count($cols)) as $chunk) {
            $rows[] = array_combine($cols, $chunk);
        }

        return $rows;
    }

    /** @return array{0: array<string,mixed>, 1: string, 2: array<int,mixed>} */
    private static function splitUpdate(string $sql, array $bindings): array
    {
        if (! preg_match('/^update\s+[`"]?\w+[`"]?\s+set\s+(.*?)(\s+where\s+.*)?$/is', $sql, $m)) {
            self::deny('unparsed update');
        }
        $set = [];
        $n = 0;
        foreach (self::splitTopLevel($m[1]) as $assign) {
            if (! preg_match('/^\s*[`"]?(?:\w+[`"]?\.[`"]?)?(\w+)[`"]?\s*=\s*(.+?)\s*$/s', $assign, $a)) {
                self::deny('unparsed update set');
            }
            $placeholders = substr_count($a[2], '?');
            if ($a[2] === '?') {
                $set[$a[1]] = $bindings[$n] ?? null;
            } elseif ($placeholders === 0) {
                $set[$a[1]] = new \stdClass; // an expression: value unknown
            } else {
                self::deny('unparsed update expression');
            }
            $n += $placeholders;
        }
        foreach ($set as $col => $val) {
            if ($val instanceof \stdClass && in_array($col, ['device_group_id', 'user_id', 'owner_user_id', 'address_book_id', 'device_id', 'is_admin', 'role_id', 'subject_id', 'subject_type'], true)) {
                self::deny("expression for $col");
            }
        }

        return [$set, trim($m[2] ?? ''), array_slice($bindings, $n)];
    }

    /** @return array{0: array<string,mixed>, 1: string, 2: array<int,mixed>} */
    private static function splitDelete(string $sql, array $bindings): array
    {
        if (! preg_match('/^delete\s+from\s+[`"]?\w+[`"]?(\s+where\s+.*)?$/is', $sql, $m)) {
            self::deny('unparsed delete');
        }

        return [[], trim($m[1] ?? ''), $bindings];
    }

    /** @return array<int,string> */
    private static function splitTopLevel(string $s): array
    {
        $out = [];
        $depth = 0;
        $cur = '';
        $quote = null;
        for ($i = 0, $len = strlen($s); $i < $len; $i++) {
            $ch = $s[$i];
            if ($quote !== null) {
                $cur .= $ch;
                if ($ch === $quote) {
                    $quote = null;
                }

                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            } elseif ($ch === ',' && $depth === 0) {
                $out[] = $cur;
                $cur = '';

                continue;
            }
            $cur .= $ch;
        }
        $out[] = $cur;

        return $out;
    }

    private static function match(string $re, string $sql): ?string
    {
        return preg_match($re, $sql, $m) ? strtolower($m[1]) : null;
    }

    private static function deny(string $why): never
    {
        throw new HttpException(403, 'Not permitted for a client admin ('.$why.').');
    }
}
