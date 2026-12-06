<?php

// Modified by GIA Consulting: GIA RD remote management settings.

namespace App\Livewire\Mgmt;

use App\Models\ConsoleAudit;
use App\Models\MgmtDeviceToken;
use App\Models\MgmtRolePermission;
use App\Models\MgmtSetting;
use App\Models\Role;
use App\Services\Mgmt\Access;
use App\Services\Mgmt\Signer;
use App\Services\Mgmt\TokenService;
use Livewire\Component;

/**
 * Kill switch, signing key status, the management permission matrix per
 * delegated role (super-admin only, like the upstream Roles screen), and the
 * enrolled-device token list.
 */
class Settings extends Component
{
    /** @var array<int,array<string,string>> role id => resource => level */
    public array $matrix = [];

    public string $flash = '';

    public function mount(): void
    {
        abort_unless(Access::allows(auth()->user(), 'manage', 'admin'), 403);
        $this->loadMatrix();
    }

    private function loadMatrix(): void
    {
        $rows = MgmtRolePermission::all()->groupBy('role_id');
        $this->matrix = [];
        foreach (Role::orderBy('name')->get() as $role) {
            foreach (Access::RESOURCES as $r) {
                $this->matrix[$role->id][$r] = (string) ($rows->get($role->id)?->firstWhere('resource', $r)?->level ?? 'none');
            }
        }
    }

    public function togglePauseAll(): void
    {
        abort_unless(Access::allows(auth()->user(), 'manage', 'admin'), 403);
        $paused = MgmtSetting::get('paused_all', '0') === '1';
        MgmtSetting::put('paused_all', $paused ? '0' : '1');
        ConsoleAudit::record('mgmt.kill_switch', $paused ? 'remote management resumed' : 'remote management PAUSED for all devices');
        $this->flash = $paused ? __('mgmt.resumed_all') : __('mgmt.paused_all');
    }

    public function toggleApprise(): void
    {
        abort_unless(Access::allows(auth()->user(), 'manage', 'admin'), 403);
        $on = MgmtSetting::get('apprise_forward', '0') === '1';
        MgmtSetting::put('apprise_forward', $on ? '0' : '1');
        ConsoleAudit::record('mgmt.settings', 'forward security events to Apprise '.($on ? 'off' : 'on'));
    }

    public function saveMatrix(): void
    {
        abort_unless(auth()->user()?->is_admin, 403);
        foreach ($this->matrix as $roleId => $levels) {
            if (! Role::whereKey((int) $roleId)->exists()) {
                continue;
            }
            foreach (Access::RESOURCES as $r) {
                $level = in_array($levels[$r] ?? 'none', Access::LEVELS, true) ? $levels[$r] : 'none';
                if ($level === 'none') {
                    MgmtRolePermission::where('role_id', $roleId)->where('resource', $r)->delete();
                } else {
                    MgmtRolePermission::updateOrCreate(['role_id' => (int) $roleId, 'resource' => $r], ['level' => $level]);
                }
            }
        }
        Access::flush();
        ConsoleAudit::record('mgmt.permissions', 'management permissions updated: '.json_encode($this->matrix));
        $this->flash = __('mgmt.saved');
    }

    public function revoke(int $tokenId): void
    {
        abort_unless(Access::allows(auth()->user(), 'manage', 'admin'), 403);
        $token = MgmtDeviceToken::with('device')->findOrFail($tokenId);
        abort_unless($token->device && Access::canSeeDevice(auth()->user(), $token->device), 404);
        app(TokenService::class)->reset($token->device, auth()->user());
    }

    public function render()
    {
        $signer = app(Signer::class);

        return view('livewire.mgmt.settings', [
            'paused' => MgmtSetting::get('paused_all', '0') === '1',
            'configEnabled' => (bool) config('mgmt.enabled'),
            'apprise' => MgmtSetting::get('apprise_forward', '0') === '1',
            'keyOk' => $signer->isConfigured(),
            'pubkey' => $signer->isConfigured() ? $signer->publicKeyBase64() : null,
            'kid' => $signer->isConfigured() ? $signer->kid() : null,
            'keyPath' => (string) config('mgmt.signing_key_path'),
            'roles' => Role::orderBy('name')->get(),
            'superAdmin' => (bool) auth()->user()?->is_admin,
            'tokens' => MgmtDeviceToken::with('device')->active()->latest('id')->limit(200)->get()
                ->filter(fn ($t) => $t->device && Access::canSeeDevice(auth()->user(), $t->device)),
        ]);
    }
}
