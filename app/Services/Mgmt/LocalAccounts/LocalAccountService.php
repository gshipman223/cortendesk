<?php

// Modified by GIA Consulting: queue local-account jobs for super-admins only.

namespace App\Services\Mgmt\LocalAccounts;

use App\Livewire\Mgmt\DeviceManage;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\MgmtJob;
use App\Models\MgmtLocalAccountOp;
use App\Models\MgmtLocalAccountSnapshot;
use App\Models\User;
use App\Services\Mgmt\InvalidParams;
use App\Services\Mgmt\JobService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Super-admins only. Client admins and tenant-role users are refused with 403
 * before a job exists. Passwords are encrypted before the job row is written
 * and never placed in the script stored on mgmt_jobs.
 */
final class LocalAccountService
{
    public const NAME_RE = '/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$/';

    public function __construct(private JobService $jobs) {}

    public static function validName(string $name): bool
    {
        return preg_match(self::NAME_RE, $name) === 1
            && ! str_ends_with($name, ' ')
            && ! str_ends_with($name, '.');
    }

    public function providerFor(Device $device): AccountProvider
    {
        return match ($device->platform()) {
            'windows' => new WindowsAccountProvider,
            default => throw new InvalidParams(__('mgmt.la_windows_only')),
        };
    }

    public function refresh(?User $user, Device $device, bool $internal = false): MgmtJob
    {
        if (! $internal) {
            $this->authorize($user, $device);
        } elseif ($user === null || ! $user->is_active || ! $user->is_admin) {
            abort(403);
        }
        $script = $this->providerFor($device)->listScript();

        return $this->queue($user, $device, MgmtLocalAccountOp::LIST, null, $script, null, null, false);
    }

    /**
     * @param  array{password?:string,password_confirmation?:string,must_change?:bool,never_expires?:bool}  $input
     */
    public function act(?User $user, Device $device, string $kind, string $account, array $input = []): MgmtJob
    {
        $this->authorize($user, $device);
        if (! in_array($kind, MgmtLocalAccountOp::KINDS, true) || $kind === MgmtLocalAccountOp::LIST) {
            throw new InvalidParams(__('mgmt.la_bad_action'));
        }
        if (! self::validName($account)) {
            throw new InvalidParams(__('mgmt.la_bad_name'));
        }

        $accounts = MgmtLocalAccountSnapshot::where('device_id', $device->id)->first()?->accounts ?? [];
        $row = collect($accounts)->firstWhere('name', $account);
        if (! is_array($row)) {
            throw new InvalidParams(__('mgmt.la_refresh_first'));
        }
        if (in_array($kind, MgmtLocalAccountOp::PASSWORD_KINDS, true) && ($row['source'] ?? '') !== 'Local') {
            throw new InvalidParams(__('mgmt.la_microsoft_online'));
        }
        if ($kind === MgmtLocalAccountOp::DISABLE && $this->isLastEnabledAdmin($accounts, $account)) {
            throw new InvalidParams(__('mgmt.la_last_admin'));
        }

        $password = null;
        $marker = null;
        $mustChange = (bool) ($input['must_change'] ?? false);
        if ($kind === MgmtLocalAccountOp::RESET_PASSWORD) {
            $password = (string) ($input['password'] ?? '');
            $confirm = (string) ($input['password_confirmation'] ?? '');
            if ($password === '' || strlen($password) > 256 || str_contains($password, "\0")) {
                throw new InvalidParams(__('mgmt.la_password_invalid'));
            }
            if (strlen($password) !== strlen($confirm) || ! hash_equals($password, $confirm)) {
                throw new InvalidParams(__('mgmt.la_password_mismatch'));
            }
            $marker = 'GIA_LA_SLOT_'.bin2hex(random_bytes(16));
        }

        $never = array_key_exists('never_expires', $input) && $input['never_expires'] !== null
            ? (bool) $input['never_expires']
            : ! (bool) ($row['password_never_expires'] ?? false);
        $script = $this->providerFor($device)->actionScript($kind, $account, [
            'marker' => $marker,
            'must_change' => $mustChange,
            'never_expires' => $never,
        ]);
        $cipher = $password === null ? null : Crypt::encryptString($password);
        $password = null;

        return $this->queue($user, $device, $kind, $account, $script, $marker, $cipher, $mustChange);
    }

    /**
     * @param  array<int,array<string,mixed>>  $accounts
     */
    public function isLastEnabledAdmin(array $accounts, string $account): bool
    {
        $enabledAdmins = 0;
        $targetIs = false;
        foreach ($accounts as $row) {
            if (! is_array($row) || empty($row['enabled']) || empty($row['is_admin'])) {
                continue;
            }
            $enabledAdmins++;
            if (($row['name'] ?? '') === $account) {
                $targetIs = true;
            }
        }

        return $targetIs && $enabledAdmins <= 1;
    }

    public function authorize(?User $user, Device $device): void
    {
        abort_unless($user !== null && $user->is_active && $user->is_admin, 403);
        abort_unless(Device::query()->visibleTo($user)->whereKey($device->id)->exists(), 404);
        $this->hitRate($user, $device);
        if ($device->platform() !== 'windows') {
            throw new InvalidParams(__('mgmt.la_windows_only'));
        }
    }

    private function hitRate(User $user, Device $device): void
    {
        $perUser = max(1, (int) config('mgmt.local_accounts.per_user_per_minute', 20));
        $perDevice = max(1, (int) config('mgmt.local_accounts.per_device_per_minute', 30));
        $userKey = 'mgmt-la|u|'.$user->id;
        $devKey = 'mgmt-la|d|'.$device->id;
        if (RateLimiter::tooManyAttempts($userKey, $perUser) || RateLimiter::tooManyAttempts($devKey, $perDevice)) {
            abort(429, __('mgmt.la_rate_limited'));
        }
        RateLimiter::hit($userKey, 60);
        RateLimiter::hit($devKey, 60);
    }

    private function queue(?User $user, Device $device, string $kind, ?string $account, string $script, ?string $marker, ?string $cipher, bool $mustChange): MgmtJob
    {
        return DB::transaction(function () use ($user, $device, $kind, $account, $script, $marker, $cipher, $mustChange) {
            $job = $this->jobs->create(
                $device,
                'script.run',
                DeviceManage::scriptParams('powershell', $script, 120, 'system'),
                $user,
                ['ttl' => 600],
            );
            MgmtLocalAccountOp::create([
                'job_id' => $job->id,
                'device_id' => $device->id,
                'kind' => $kind,
                'account_name' => $account,
                'marker' => $marker,
                'ciphertext' => $cipher,
                'must_change' => $mustChange,
            ]);
            $this->auditQueued($user, $device, $kind, $account);

            return $job;
        });
    }

    private function auditQueued(?User $user, Device $device, string $kind, ?string $account): void
    {
        $who = $account ? "account {$account}" : 'accounts';
        $summary = Str::limit("{$kind} {$who} on {$device->rustdesk_id}: queued", 250, '');
        if ($user !== null) {
            ConsoleAudit::record('mgmt.local_account', $summary, 'device', (string) $device->rustdesk_id);
        }
    }
}
