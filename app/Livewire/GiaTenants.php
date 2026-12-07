<?php

// Modified by GIA Consulting: GIA RD multi-tenancy (client admins), phase 1; tenant trees (phase 2).

namespace App\Livewire;

use App\Models\GiaTenant;
use App\Models\User;
use App\Services\Tenants\TenantManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Livewire\Component;

/**
 * Tenants (super-admins only): create and rename tenants, appoint and remove
 * client admins (an existing user or a new one), and see what each tenant
 * holds. Devices and users join a tenant through the upstream screens, by
 * moving them into the tenant's groups.
 */
class GiaTenants extends Component
{
    public string $newName = '';

    public string $newSlug = '';

    public ?int $renaming = null;

    public string $renameName = '';

    public ?int $appointFor = null;

    public string $appointMode = 'existing';

    public int $appointUserId = 0;

    public string $nuUsername = '';

    public string $nuName = '';

    public string $nuEmail = '';

    public string $nuPassword = '';

    /** Phase 2: the tenant whose sub-group trees are shown (read-only for super-admins). */
    public ?int $treeFor = null;

    public string $flash = '';

    public string $error = '';

    public function mount(): void
    {
        $this->authorizeAdmin();
    }

    private function authorizeAdmin(): User
    {
        $user = auth()->user();
        abort_unless($user?->is_admin, 403);

        return $user;
    }

    public function createTenant(): void
    {
        $by = $this->authorizeAdmin();
        $this->validate(['newName' => ['required', 'string', 'max:160'], 'newSlug' => ['nullable', 'string', 'max:80']]);
        $this->attempt(function () use ($by) {
            $t = TenantManager::create($by, $this->newName, $this->newSlug ?: null);
            $this->reset('newName', 'newSlug');
            $this->flash = __('gia_tenants.created', ['name' => $t->name]);
        });
    }

    public function startRename(int $id): void
    {
        $this->authorizeAdmin();
        $t = GiaTenant::findOrFail($id);
        $this->renaming = $t->id;
        $this->renameName = $t->name;
    }

    public function saveRename(): void
    {
        $by = $this->authorizeAdmin();
        $t = GiaTenant::findOrFail((int) $this->renaming);
        $this->validate(['renameName' => ['required', 'string', 'max:160']]);
        $this->attempt(function () use ($by, $t) {
            TenantManager::rename($by, $t, $this->renameName);
            $this->renaming = null;
        });
    }

    public function cancel(): void
    {
        $this->reset('renaming', 'renameName', 'appointFor', 'appointUserId', 'nuUsername', 'nuName', 'nuEmail', 'nuPassword', 'error');
        $this->resetValidation();
    }

    public function startAppoint(int $id): void
    {
        $this->authorizeAdmin();
        $this->cancel();
        $this->appointFor = GiaTenant::findOrFail($id)->id;
        $this->appointMode = 'existing';
    }

    public function appoint(): void
    {
        $by = $this->authorizeAdmin();
        $t = GiaTenant::findOrFail((int) $this->appointFor);

        if ($this->appointMode === 'new') {
            $data = $this->validate([
                'nuUsername' => ['required', 'string', 'max:255', Rule::unique('users', 'username')],
                'nuName' => ['nullable', 'string', 'max:255'],
                'nuEmail' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')],
                'nuPassword' => ['required', 'string', 'min:8'],
            ]);
            $this->attempt(function () use ($by, $t, $data) {
                $u = TenantManager::appointNew($by, $t, [
                    'username' => $data['nuUsername'], 'name' => $data['nuName'] ?? '', 'email' => $data['nuEmail'] ?? '', 'password' => $data['nuPassword'],
                ]);
                $this->cancel();
                $this->flash = __('gia_tenants.appointed', ['user' => $u->username, 'tenant' => $t->name]);
            });

            return;
        }

        $user = User::find($this->appointUserId);
        if ($user === null) {
            $this->addError('appointUserId', __('gia_tenants.err_pick_user'));

            return;
        }
        $this->attempt(function () use ($by, $t, $user) {
            TenantManager::appoint($by, $t, $user);
            $this->cancel();
            $this->flash = __('gia_tenants.appointed', ['user' => $user->username, 'tenant' => $t->name]);
        });
    }

    public function showTree(int $id): void
    {
        $this->authorizeAdmin();
        $this->treeFor = $this->treeFor === $id ? null : GiaTenant::findOrFail($id)->id;
    }

    public function removeAdmin(int $tenantId, int $userId): void
    {
        $by = $this->authorizeAdmin();
        TenantManager::remove($by, GiaTenant::findOrFail($tenantId), User::findOrFail($userId));
        $this->flash = __('gia_tenants.removed');
    }

    private function attempt(callable $fn): void
    {
        $this->error = '';
        try {
            $fn();
        } catch (InvalidArgumentException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function render()
    {
        $this->authorizeAdmin();
        $tenants = GiaTenant::orderBy('name')->get();
        $adminRows = DB::table('gia_tenant_admins')->join('users', 'users.id', '=', 'gia_tenant_admins.user_id')
            ->select('gia_tenant_admins.tenant_id', 'users.id', 'users.username', 'users.name', 'users.is_active')
            ->orderBy('users.username')->get()->groupBy('tenant_id');

        $treeTenant = $this->treeFor ? $tenants->firstWhere('id', $this->treeFor) : null;

        return view('livewire.gia-tenants', [
            'treeTenant' => $treeTenant,
            'trees' => $treeTenant ? [
                'device' => \App\Services\Tenants\TenantGroups::flatTree($treeTenant, 'device'),
                'user' => \App\Services\Tenants\TenantGroups::flatTree($treeTenant, 'user'),
            ] : [],
            'roleCounts' => DB::table('gia_tenant_roles')->selectRaw('tenant_id, count(*) as n')->groupBy('tenant_id')->pluck('n', 'tenant_id'),
            'tenants' => $tenants,
            'counts' => $tenants->mapWithKeys(fn (GiaTenant $t) => [$t->id => TenantManager::counts($t)]),
            'admins' => $adminRows,
            'candidates' => $this->appointFor
                ? User::where('is_admin', false)->whereNotIn('id', DB::table('gia_tenant_admins')->select('user_id'))->orderBy('username')->limit(500)->get(['id', 'username', 'name'])
                : collect(),
        ]);
    }
}
