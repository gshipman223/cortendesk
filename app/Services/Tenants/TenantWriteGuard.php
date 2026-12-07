<?php

// Modified by GIA Consulting: GIA RD multi-tenancy (client admins), phase 1.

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
    ];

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
        $this->checkRows($table, $where, $whereBindings, $connection, $ctx);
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
        }
        unset($userTargets);
    }

    /** The rows an UPDATE/DELETE would touch must all be the tenant's. */
    private function checkRows(string $table, string $where, array $bindings, Connection $connection, TenantContext $ctx): void
    {
        $actor = (int) $ctx->actor()?->id;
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
