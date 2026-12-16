<?php

// Modified by GIA Consulting: Local Accounts panel on a device's Manage tab.

namespace App\Livewire\Mgmt;

use App\Models\Device;
use App\Models\MgmtJob;
use App\Models\MgmtLocalAccountOp;
use App\Models\MgmtLocalAccountSnapshot;
use App\Services\Mgmt\InvalidParams;
use App\Services\Mgmt\LocalAccounts\LocalAccountService;
use App\Services\Mgmt\LocalAccounts\LocalAccountVault;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Super-admins manage a Windows device's local OS accounts. The password
 * properties are cleared before render and again on dehydrate, so a snapshot
 * never carries them after the action runs.
 */
class LocalAccounts extends Component
{
    #[Locked]
    public int $deviceId = 0;

    #[Locked]
    public ?string $dialog = null;

    #[Locked]
    public string $account = '';

    #[Locked]
    public bool $neverExpires = true;

    public string $password = '';

    public string $passwordConfirm = '';

    public bool $mustChange = false;

    public string $note = '';

    public bool $noteOk = true;

    public function mount(int $deviceId = 0): void
    {
        abort_unless(auth()->user()?->is_admin === true, 403);
        abort_unless($deviceId > 0, 404);
        $this->deviceId = $deviceId;
        $this->device();
    }

    public function refreshAccounts(): void
    {
        $this->blankSecrets();
        try {
            app(LocalAccountService::class)->refresh(auth()->user(), $this->device());
            $this->note = __('mgmt.la_refresh_queued');
            $this->noteOk = true;
        } catch (InvalidParams $e) {
            $this->note = $e->getMessage();
            $this->noteOk = false;
        }
    }

    public function open(string $action, string $account): void
    {
        $this->blankSecrets();
        abort_unless(in_array($action, MgmtLocalAccountOp::KINDS, true) && $action !== MgmtLocalAccountOp::LIST, 400);
        $row = collect($this->rows())->firstWhere('name', $account);
        if (! is_array($row)) {
            $this->note = __('mgmt.la_refresh_first');
            $this->noteOk = false;

            return;
        }
        if (in_array($action, MgmtLocalAccountOp::PASSWORD_KINDS, true) && ($row['source'] ?? '') !== 'Local') {
            $this->note = __('mgmt.la_microsoft_online');
            $this->noteOk = false;

            return;
        }
        $this->dialog = $action;
        $this->account = $account;
        $this->mustChange = false;
        $this->neverExpires = ! (bool) ($row['password_never_expires'] ?? false);
        $this->note = '';
    }

    public function close(): void
    {
        $this->dialog = null;
        $this->account = '';
        $this->blankSecrets();
    }

    public function submit(): void
    {
        $password = $this->password;
        $confirm = $this->passwordConfirm;
        $this->blankSecrets();
        $action = (string) $this->dialog;
        $account = $this->account;
        try {
            app(LocalAccountService::class)->act(auth()->user(), $this->device(), $action, $account, [
                'password' => $password,
                'password_confirmation' => $confirm,
                'must_change' => $this->mustChange,
                'never_expires' => $this->neverExpires,
            ]);
            $this->dialog = null;
            $this->note = __('mgmt.la_queued');
            $this->noteOk = true;
        } catch (InvalidParams $e) {
            $message = $e->getMessage();
            if ($password !== '' && str_contains($message, $password)) {
                $message = __('mgmt.la_job_failed');
            }
            $this->note = $message;
            $this->noteOk = false;
        } finally {
            $password = '';
            $confirm = '';
            $this->blankSecrets();
        }
    }

    public function device(): Device
    {
        return Device::query()->visibleTo(auth()->user())->findOrFail($this->deviceId);
    }

    public function render()
    {
        $device = $this->device();
        $snap = MgmtLocalAccountSnapshot::where('device_id', $device->id)->first();
        $rows = $snap?->accounts ?? [];
        $latest = MgmtLocalAccountOp::where('device_id', $device->id)->latest('id')->first();
        $job = $latest ? MgmtJob::find($latest->job_id) : null;
        $pending = $job !== null && ! $job->isTerminal();

        return view('livewire.mgmt.local-accounts', [
            'device' => $device,
            'rows' => $rows,
            'fetchedAt' => $snap?->fetched_at,
            'listError' => $snap?->error,
            'pending' => $pending,
            'latest' => $latest,
            'job' => $job,
            'status' => $this->status($latest, $job, $rows),
            'lastAdmins' => collect($rows)->filter(fn ($r) => ! empty($r['enabled']) && ! empty($r['is_admin']))->pluck('name')->all(),
            'windows' => $device->platform() === 'windows',
        ]);
    }

    /**
     * @param  array<int,array<string,mixed>>  $rows
     */
    private function status(?MgmtLocalAccountOp $op, ?MgmtJob $job, array $rows): ?string
    {
        if ($op === null || $job === null) {
            return null;
        }
        $write = MgmtLocalAccountOp::where('device_id', $op->device_id)
            ->where('kind', '!=', MgmtLocalAccountOp::LIST)->latest('id')->first();
        if ($op->kind === MgmtLocalAccountOp::LIST && $write !== null && $write->id < $op->id && $job->isSuccess()) {
            $writeJob = MgmtJob::find($write->job_id);
            if ($writeJob !== null && $writeJob->isSuccess()) {
                return __('mgmt.la_done', ['action' => self::kindLabel($write->kind), 'account' => $write->account_name ?: '']);
            }
            if ($writeJob !== null && $writeJob->isTerminal()) {
                return LocalAccountVault::publicError($writeJob->reason);
            }
        }
        $label = self::kindLabel($op->kind);
        if (! $job->isTerminal()) {
            return __('mgmt.la_working', ['action' => $label, 'account' => $op->account_name ?: '', 'state' => __("mgmt.state_{$job->state}")]);
        }
        if ($job->isSuccess()) {
            return $op->kind === MgmtLocalAccountOp::LIST
                ? __('mgmt.la_listed', ['count' => count($rows)])
                : __('mgmt.la_done', ['action' => $label, 'account' => $op->account_name ?: '']);
        }

        return LocalAccountVault::publicError($job->reason);
    }

    /** @return array<int,array<string,mixed>> */
    private function rows(): array
    {
        return MgmtLocalAccountSnapshot::where('device_id', $this->deviceId)->first()?->accounts ?? [];
    }

    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            'list' => __('mgmt.la_kind_list'),
            'reset_password' => __('mgmt.la_kind_reset_password'),
            'remove_password' => __('mgmt.la_kind_remove_password'),
            'password_never_expires' => __('mgmt.la_kind_password_never_expires'),
            'enable' => __('mgmt.la_kind_enable'),
            'disable' => __('mgmt.la_kind_disable'),
            'unlock' => __('mgmt.la_kind_unlock'),
            default => $kind,
        };
    }

    public static function confirmText(string $kind, string $account): string
    {
        return match ($kind) {
            'reset_password' => __('mgmt.la_confirm_reset_password', ['account' => $account]),
            'remove_password' => __('mgmt.la_confirm_remove_password', ['account' => $account]),
            'password_never_expires' => __('mgmt.la_confirm_password_never_expires', ['account' => $account]),
            'enable' => __('mgmt.la_confirm_enable', ['account' => $account]),
            'disable' => __('mgmt.la_confirm_disable', ['account' => $account]),
            'unlock' => __('mgmt.la_confirm_unlock', ['account' => $account]),
            default => '',
        };
    }

    public static function sourceLabel(string $source): string
    {
        return match ($source) {
            'Local' => __('mgmt.la_source_local'),
            'MicrosoftAccount' => __('mgmt.la_source_microsoft'),
            'ActiveDirectory' => __('mgmt.la_source_directory'),
            'AzureAD' => __('mgmt.la_source_azure'),
            default => __('mgmt.la_source_unknown'),
        };
    }

    private function blankSecrets(): void
    {
        $this->password = '';
        $this->passwordConfirm = '';
    }
}
