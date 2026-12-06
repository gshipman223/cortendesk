<?php

// Modified by GIA Consulting: GIA RD remote management, package library + package-manager catalogue.

namespace App\Livewire\Mgmt;

use App\Livewire\Mgmt\Concerns\CreatesJobs;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\MgmtCatalogEntry;
use App\Models\MgmtPackage;
use App\Models\MgmtUpload;
use App\Services\Mgmt\Access;
use App\Services\Mgmt\Actions;
use App\Services\Mgmt\FileStore;
use App\Services\Mgmt\JobService;
use App\Services\Mgmt\StepUp;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Packages extends Component
{
    use CreatesJobs;

    // upload form
    public bool $showUpload = false;

    public string $uploadToken = '';

    public string $name = '';

    public string $version = '';

    public string $platform = 'windows';

    public string $arch = 'x86_64';

    public string $kind = 'msi';

    public string $silentArgs = '';

    public string $uninstallType = '';

    public string $uninstallValue = '';

    public string $detectType = '';

    public string $detectValue = '';

    public string $notes = '';

    // deploy
    #[Locked]
    public ?int $deployId = null;

    public string $deployTarget = 'devices'; // devices | group

    public int $deployGroup = 0;

    /** @var array<int,int|string> */
    public array $deployDevices = [];

    public int $canary = 0;

    // catalogue
    public string $catName = '';

    public string $catManager = 'winget';

    public string $catRef = '';

    public function mount(): void
    {
        abort_unless(Access::allows(auth()->user(), 'software', 'viewer'), 403);
    }

    public function openUpload(): void
    {
        $this->requireMgmt('software', 'admin');
        $this->reset(['uploadToken', 'name', 'version', 'silentArgs', 'uninstallType', 'uninstallValue', 'detectType', 'detectValue', 'notes']);
        $this->showUpload = true;
    }

    public function updatedKind(string $kind): void
    {
        $this->platform = match ($kind) {
            'msi', 'exe' => 'windows',
            'pkg', 'dmg' => 'macos',
            default => 'linux',
        };
        $this->silentArgs = match ($kind) {
            'msi' => '/qn /norestart',
            'exe' => '/S',
            default => '',
        };
    }

    public function savePackage(): void
    {
        $this->requireMgmt('software', 'admin');
        $data = $this->validate([
            'name' => ['required', 'string', 'max:160'],
            'version' => ['nullable', 'string', 'max:64'],
            'platform' => ['required', Rule::in(MgmtPackage::PLATFORMS)],
            'arch' => ['required', Rule::in(MgmtPackage::ARCHES)],
            'kind' => ['required', Rule::in(MgmtPackage::KINDS)],
            'silentArgs' => ['nullable', 'string', 'max:1024'],
            'uninstallType' => ['nullable', Rule::in(['', 'product_code', 'uninstall_cmd', 'pkg_id', 'app_path'])],
            'uninstallValue' => ['nullable', 'string', 'max:1024'],
            'detectType' => ['nullable', Rule::in(['', 'display_name', 'file', 'product_code', 'pkg_id'])],
            'detectValue' => ['nullable', 'string', 'max:512'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $uninstall = null;
        if ($data['uninstallType'] && trim((string) $data['uninstallValue']) !== '') {
            $uninstall = [$data['uninstallType'] => trim($data['uninstallValue'])];
            try {
                Actions::validate('software.uninstall', ['kind' => $data['kind']] + $uninstall);
            } catch (\App\Services\Mgmt\InvalidParams $e) {
                $this->addError('uninstallValue', $e->getMessage());

                return;
            }
        }

        $upload = MgmtUpload::where('token', $this->uploadToken)->where('user_id', auth()->id())->where('purpose', 'package')->first();
        if ($upload === null) {
            $this->addError('uploadToken', __('mgmt.upload_first'));

            return;
        }
        $store = app(FileStore::class);
        try {
            $stored = $store->finish($upload, $store->packageRoot());
        } catch (\RuntimeException $e) {
            $this->addError('uploadToken', $e->getMessage());

            return;
        }

        $pkg = MgmtPackage::create([
            'name' => $data['name'], 'version' => $data['version'] ?: null, 'platform' => $data['platform'],
            'arch' => $data['arch'], 'kind' => $data['kind'], 'filename' => $stored['filename'], 'size' => $stored['size'],
            'sha256' => $stored['sha256'], 'storage_path' => $stored['path'], 'silent_args' => $data['silentArgs'] ?: null,
            'uninstall' => $uninstall,
            'detect' => $data['detectType'] && $data['detectValue'] ? [$data['detectType'] => $data['detectValue']] : null,
            'notes' => $data['notes'] ?: null, 'uploaded_by' => auth()->id(),
        ]);
        ConsoleAudit::record('mgmt.package.upload', "uploaded package {$pkg->label()} ({$pkg->filename}, {$pkg->size} bytes, sha256 {$pkg->sha256})", 'mgmt_package', (string) $pkg->id);
        $this->showUpload = false;
        $this->ok(__('mgmt.package_saved', ['name' => $pkg->label()]));
    }

    public function deletePackage(int $id): void
    {
        $this->requireMgmt('software', 'admin');
        $pkg = MgmtPackage::findOrFail($id);
        $store = app(FileStore::class);
        if ($store->isInside($pkg->storage_path)) {
            @unlink($pkg->storage_path);
        }
        ConsoleAudit::record('mgmt.package.delete', "deleted package {$pkg->label()} (sha256 {$pkg->sha256})", 'mgmt_package', (string) $pkg->id);
        $pkg->delete();
        $this->ok(__('mgmt.package_deleted'));
    }

    // ------------------------------------------------------------ deploy ---

    public function openDeploy(int $id): void
    {
        $this->requireMgmt('software', 'operator');
        $this->deployId = MgmtPackage::findOrFail($id)->id;
        $this->deployTarget = 'devices';
        $this->deployDevices = [];
        $this->deployGroup = 0;
        $this->canary = 0;
    }

    public function closeDeploy(): void
    {
        $this->deployId = null;
    }

    public function deploy(): void
    {
        $this->requireMgmt('software', 'operator');
        $pkg = MgmtPackage::findOrFail((int) $this->deployId);
        $user = auth()->user();
        $q = Device::query()->visibleTo($user);

        if ($this->deployTarget === 'group') {
            // Group-wide deploys: software admin + step-up.
            $this->requireMgmt('software', 'admin');
            if (! StepUp::fresh()) {
                $this->askStepUp(['method' => 'replayDeploy', 'args' => []]);

                return;
            }
            $group = DeviceGroup::findOrFail($this->deployGroup);
            $devices = $q->where('device_group_id', $group->id)->orderBy('id')->get();
            $target = 'group '.$group->name;
        } else {
            $devices = $q->whereIn('id', array_map('intval', $this->deployDevices))->orderBy('id')->get();
            $target = trans_choice('mgmt.n_devices', $devices->count());
        }
        $devices = $devices->filter(fn (Device $d) => $d->platform() === $pkg->platform)->values();
        if ($devices->isEmpty()) {
            $this->fail(__('mgmt.no_matching_devices'));

            return;
        }

        $result = app(JobService::class)->createBatch($devices, 'software.install', DeviceManage::installParams($pkg), $user,
            'Deploy '.$pkg->label(), $target, max(0, $this->canary));
        $this->deployId = null;
        $this->ok(__('mgmt.batch_created', ['n' => $result['created']]).' '.($result['skipped'] ? __('mgmt.skipped', ['list' => implode(', ', array_keys($result['skipped']))]) : ''));
        $this->redirect(route('mgmt.jobs').'?batch='.$result['batch']->ulid, navigate: false);
    }

    protected function replayDeploy(): void
    {
        $this->deploy();
    }

    protected function stepUpReplayable(): array
    {
        return ['replayDeploy'];
    }

    // --------------------------------------------------------- catalogue ---

    public function addCatalog(): void
    {
        $this->requireMgmt('software', 'admin');
        $data = $this->validate([
            'catName' => ['required', 'string', 'max:160'],
            'catManager' => ['required', Rule::in(MgmtCatalogEntry::MANAGERS)],
            'catRef' => ['required', 'regex:'.Actions::PKG_ID_RE, Rule::unique('mgmt_catalog_entries', 'package_ref')->where('manager', $this->catManager)],
        ]);
        $e = MgmtCatalogEntry::create(['name' => $data['catName'], 'manager' => $data['catManager'], 'package_ref' => $data['catRef'], 'created_by' => auth()->id()]);
        ConsoleAudit::record('mgmt.catalog.add', "catalogue {$e->manager}:{$e->package_ref} ({$e->name})", 'mgmt_catalog', (string) $e->id);
        $this->reset(['catName', 'catRef']);
    }

    public function deleteCatalog(int $id): void
    {
        $this->requireMgmt('software', 'admin');
        $e = MgmtCatalogEntry::findOrFail($id);
        ConsoleAudit::record('mgmt.catalog.delete', "catalogue {$e->manager}:{$e->package_ref} removed", 'mgmt_catalog', (string) $e->id);
        $e->delete();
    }

    public function render()
    {
        $user = auth()->user();
        $pkg = $this->deployId ? MgmtPackage::find($this->deployId) : null;

        return view('livewire.mgmt.packages', [
            'packages' => MgmtPackage::with('uploader')->orderBy('name')->orderByDesc('id')->get(),
            'catalog' => MgmtCatalogEntry::orderBy('manager')->orderBy('name')->get(),
            'isAdmin' => Access::allows($user, 'software', 'admin'),
            'canDeploy' => Access::allows($user, 'software', 'operator'),
            'deployPkg' => $pkg,
            'deployCandidates' => $pkg ? Device::query()->visibleTo($user)->orderBy('hostname')->get()->filter(fn ($d) => $d->platform() === $pkg->platform)->values() : collect(),
            'groups' => $pkg ? DeviceGroup::orderBy('name')->get()->filter(fn ($g) => $user->is_admin || in_array($g->id, $user->accessibleDeviceGroupIds(), true)) : collect(),
            'maxMb' => (int) config('mgmt.package_max_mb'),
        ]);
    }
}
