<?php

// Modified by GIA Consulting: GIA RD multi-tenancy phase 2, a tenant's sub-group tree.

namespace App\Livewire;

use App\Models\Device;
use App\Models\User;
use App\Services\Tenants\TenantContext;
use App\Services\Tenants\TenantGroups;
use InvalidArgumentException;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Sub-groups of the signed-in client admin's (or role holder's) tenant, as an
 * indented tree: create, rename, move and delete sub-groups; move devices
 * and users between the tenant's groups. Every action is validated by
 * TenantGroups against the TenantContext and passes the SQL write guard;
 * this component holds no identity it trusts.
 */
class GiaTenantGroups extends Component
{
    public string $tab = 'device';

    /** '' | create | rename | move | moveDevice | moveUser */
    public string $form = '';

    public int $targetId = 0;

    public int $parentId = 0;

    public string $name = '';

    public string $note = '';

    public int $memberId = 0;

    public string $flash = '';

    public string $error = '';

    public function mount(): void
    {
        $ctx = TenantContext::get();
        abort_unless($ctx->active() && $ctx->allows('group', 'r'), 404);
    }

    public function setTab(string $tab): void
    {
        $this->tab = $tab === 'user' ? 'user' : 'device';
        $this->closeForm();
    }

    public function startCreate(int $parentId): void
    {
        $this->open('create');
        $this->parentId = $parentId;
    }

    public function startRename(int $id): void
    {
        $this->open('rename');
        $row = collect($this->tree())->firstWhere('id', $id) ?? abort(404);
        $this->targetId = $id;
        $this->name = $row['name'];
        $this->note = (string) $row['note'];
    }

    public function startMove(int $id): void
    {
        $this->open('move');
        $this->targetId = $id;
    }

    public function startMoveDevice(int $groupId = 0): void
    {
        $this->open('moveDevice');
        $this->tab = 'device';
        $this->parentId = $groupId;
    }

    public function startMoveUser(int $groupId = 0): void
    {
        $this->open('moveUser');
        $this->tab = 'user';
        $this->parentId = $groupId;
    }

    public function submit(): void
    {
        $this->attempt(function () {
            match ($this->form) {
                'create' => TenantGroups::create($this->tab, $this->parentId, $this->name, $this->note),
                'rename' => TenantGroups::rename($this->tab, $this->targetId, $this->name, $this->note),
                'move' => TenantGroups::move($this->tab, $this->targetId, $this->parentId),
                'moveDevice' => TenantGroups::moveDevice($this->memberId, $this->parentId),
                'moveUser' => TenantGroups::moveUser($this->memberId, $this->parentId),
                default => abort(403),
            };
            $this->closeForm();
            $this->flash = __('gia_tenants.saved');
        });
    }

    public function deleteGroup(int $id): void
    {
        $this->attempt(function () use ($id) {
            TenantGroups::delete($this->tab, $id);
            $this->flash = __('gia_tenants.group_deleted');
        });
    }

    public function closeForm(): void
    {
        $this->reset('form', 'targetId', 'parentId', 'name', 'note', 'memberId', 'error');
    }

    private function open(string $form): void
    {
        $this->closeForm();
        $this->flash = '';
        $this->form = $form;
    }

    /** Business-rule refusals become a message; tampering (403/404) stays an HTTP error. */
    private function attempt(callable $fn): void
    {
        $this->error = '';
        try {
            $fn();
        } catch (InvalidArgumentException $e) {
            $this->error = $e->getMessage();
        } catch (HttpException $e) {
            if ($e->getStatusCode() !== 409) {
                throw $e;
            }
            $this->error = $e->getMessage();
        }
    }

    /** @return array<int,array<string,mixed>> */
    private function tree(): array
    {
        $ctx = TenantContext::get();

        return TenantGroups::flatTree($ctx->tenant(), $this->tab, $this->tab === 'device' && $ctx->isRoleHolder() ? $ctx->deviceGroupIds() : null);
    }

    public function render()
    {
        $ctx = TenantContext::get();
        $tree = $this->tree();

        return view('livewire.gia-tenant-groups', [
            'tenant' => $ctx->tenant(),
            'tree' => $tree,
            'canWrite' => $ctx->allows('group', 'rw'),
            'canMoveDevices' => $ctx->allows('group', 'rw') && $ctx->allows('device', 'rw'),
            'canMoveUsers' => $ctx->allows('group', 'rw') && $ctx->allows('user', 'rw'),
            'maxDepth' => TenantContext::MAX_DEPTH,
            'devices' => $this->form === 'moveDevice' ? Device::withTrashed()->orderBy('hostname')->limit(1000)->get(['id', 'hostname', 'alias', 'rustdesk_id', 'device_group_id']) : collect(),
            'users' => $this->form === 'moveUser' ? User::query()->whereIn('id', $ctx->editableUserIds() ?: [0])->orderBy('username')->get(['id', 'username', 'name']) : collect(),
        ]);
    }
}
