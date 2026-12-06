<?php

// Modified by GIA Consulting: GIA RD remote management, device-list row and bulk actions.

namespace App\Livewire\Mgmt;

use App\Livewire\Mgmt\Concerns\CreatesJobs;
use App\Models\Device;
use App\Models\MgmtJobBatch;
use App\Models\MgmtPackage;
use App\Models\MgmtScript;
use App\Services\Mgmt\Access;
use App\Services\Mgmt\InvalidParams;
use App\Services\Mgmt\JobService;
use App\Services\Mgmt\WakeOnLan;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * One instance on the Devices screen. Row kebabs and the bulk bar dispatch
 * browser events here; this component owns the confirm modal and creates a
 * single job or a batch. Device ids from the page are re-filtered through
 * Device::visibleTo — the page is never trusted.
 */
class FleetActions extends Component
{
    use CreatesJobs;

    public const ACTIONS = ['power.restart', 'power.shutdown', 'session.lock', 'user.message', 'wol.send', 'status.refresh', 'script.run', 'software.install'];

    /** @var array<int,int> */
    #[Locked]
    public array $ids = [];

    #[Locked]
    public ?string $action = null;

    public int $delay = 60;

    public string $message = '';

    public string $title = '';

    public bool $force = false;

    public int $scriptId = 0;

    public int $packageId = 0;

    public int $canary = 0;

    public ?string $batchUlid = null;

    #[On('mgmt-row-action')]
    public function rowAction(int $id, string $action): void
    {
        $this->open([$id], $action);
    }

    #[On('mgmt-bulk-action')]
    public function bulkAction(array $ids, string $action): void
    {
        $this->open($ids, $action);
    }

    private function open(array $ids, string $action): void
    {
        abort_unless(in_array($action, self::ACTIONS, true), 400);
        abort_unless(Access::any(auth()->user()), 403);
        $this->ids = Device::query()->visibleTo(auth()->user())->whereIn('id', array_map('intval', array_slice($ids, 0, 1000)))->pluck('id')->all();
        $this->action = $action;
        $this->delay = 60;
        $this->message = '';
        $this->title = '';
        $this->force = false;
        $this->canary = 0;
        $this->batchUlid = null;
        $this->flash = '';
    }

    public function close(): void
    {
        $this->action = null;
        $this->ids = [];
    }

    public function submit(): void
    {
        $user = auth()->user();
        $action = (string) $this->action;
        abort_unless(in_array($action, self::ACTIONS, true), 400);
        if (! Access::canRun($user, $action)) {
            $this->fail(__('mgmt.not_permitted'));

            return;
        }
        $devices = Device::query()->visibleTo($user)->whereIn('id', $this->ids)->orderBy('id')->get();
        if ($devices->isEmpty()) {
            $this->fail(__('mgmt.no_devices'));

            return;
        }

        if ($action === 'wol.send') {
            $this->wakeAll($devices);

            return;
        }

        $params = match ($action) {
            'power.restart', 'power.shutdown' => array_filter(['delay' => max(0, min(3600, $this->delay)), 'message' => trim($this->message) ?: null, 'force' => $this->force ?: null], fn ($v) => $v !== null),
            'user.message' => array_filter(['title' => trim($this->title) ?: null, 'message' => $this->message], fn ($v) => $v !== null),
            'script.run' => $this->scriptParams(),
            'software.install' => $this->installParams(),
            default => [],
        };
        if ($params === null) {
            return;
        }

        // Large deploys (> 10 devices) need step-up, like group-wide deploys.
        if ($action === 'software.install' && $devices->count() > 10 && ! \App\Services\Mgmt\StepUp::fresh()) {
            $this->askStepUp(['method' => 'replaySubmit', 'args' => []]);

            return;
        }

        if ($devices->count() === 1) {
            if ($this->issue($devices->first(), $action, $params)) {
                $this->action = null;
            }

            return;
        }

        $result = app(JobService::class)->createBatch($devices, $action, $params, $user,
            __('mgmt.action_'.str_replace('.', '_', $action)), trans_choice('mgmt.n_devices', $devices->count()), max(0, $this->canary));
        $this->batchUlid = $result['batch']->ulid;
        $skipped = $result['skipped'] ? ' '.__('mgmt.skipped', ['list' => collect($result['skipped'])->map(fn ($r, $id) => "$id: $r")->implode('; ')]) : '';
        $this->ok(__('mgmt.batch_created', ['n' => $result['created']]).$skipped);
        $this->action = null;
    }

    protected function replaySubmit(): void
    {
        $this->submit();
    }

    protected function stepUpReplayable(): array
    {
        return ['replayIssue', 'replaySubmit'];
    }

    private function scriptParams(): ?array
    {
        $script = MgmtScript::find($this->scriptId);
        $need = $script && $script->operator_safe && $script->min_level === 'operator' ? 'operator' : 'admin';
        if ($script === null || ! Access::allows(auth()->user(), 'scripts', $need)) {
            $this->fail(__('mgmt.pick_script'));

            return null;
        }

        return DeviceManage::scriptParams($script->interpreter, $script->content, $script->timeout, $script->run_as);
    }

    private function installParams(): ?array
    {
        $pkg = MgmtPackage::find($this->packageId);
        if ($pkg === null) {
            $this->fail(__('mgmt.pick_package'));

            return null;
        }

        return DeviceManage::installParams($pkg);
    }

    /** Wake each offline device via the best relay on its network. */
    private function wakeAll($devices): void
    {
        $user = auth()->user();
        $sent = 0;
        $skipped = [];
        foreach ($devices as $d) {
            $relay = WakeOnLan::relaysFor($d, $user)->first();
            $macs = WakeOnLan::macsOf($d);
            if ($relay === null || $macs === []) {
                $skipped[] = $d->rustdesk_id;

                continue;
            }
            try {
                app(JobService::class)->create($relay['device'], 'wol.send', array_filter(['macs' => $macs, 'broadcast' => $relay['broadcast'], 'port' => 9]), $user);
                $sent++;
            } catch (InvalidParams) {
                $skipped[] = $d->rustdesk_id;
            }
        }
        $this->ok(__('mgmt.wol_sent', ['n' => $sent]).($skipped ? ' '.__('mgmt.wol_skipped', ['list' => implode(', ', $skipped)]) : ''));
        $this->action = null;
    }

    public function render()
    {
        $user = auth()->user();

        return view('livewire.mgmt.fleet-actions', [
            'count' => count($this->ids),
            'scripts' => $this->action === 'script.run' ? MgmtScript::orderBy('name')->get()->filter(fn ($s) => Access::allows($user, 'scripts', $s->operator_safe && $s->min_level === 'operator' ? 'operator' : 'admin')) : collect(),
            'packages' => $this->action === 'software.install' ? MgmtPackage::orderBy('name')->get() : collect(),
            'batch' => $this->batchUlid ? MgmtJobBatch::where('ulid', $this->batchUlid)->first() : null,
        ]);
    }
}
