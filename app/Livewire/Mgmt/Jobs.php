<?php

// Modified by GIA Consulting: GIA RD remote management, fleet jobs, batches and schedules.

namespace App\Livewire\Mgmt;

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\MgmtJob;
use App\Models\MgmtJobBatch;
use App\Models\MgmtSchedule;
use App\Models\MgmtScript;
use App\Services\Mgmt\Access;
use App\Services\Mgmt\Actions;
use App\Services\Mgmt\InvalidParams;
use App\Services\Mgmt\ScheduleService;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Jobs extends Component
{
    use WithPagination;

    protected string $paginationTheme = 'bootstrap';

    /** Batch to show per-device progress for. */
    #[Url]
    public string $batch = '';

    #[Url]
    public string $state = '';

    public string $search = '';

    // schedule form
    public bool $showSchedule = false;

    public string $sName = '';

    public string $sAction = 'status.refresh';

    public int $sScript = 0;

    public int $sDelay = 300;

    public string $sMessage = '';

    public string $sTarget = 'group';

    public int $sGroup = 0;

    /** @var array<int,int|string> */
    public array $sDevices = [];

    public string $sFrequency = 'daily';

    public string $sTime = '03:00';

    public int $sWeekday = 0;

    public string $sDate = '';

    public string $flash = '';

    public const SCHEDULABLE = ['status.refresh', 'power.restart', 'script.run', 'software.list', 'agent.ping'];

    public function mount(): void
    {
        abort_unless(Access::allows(auth()->user(), 'manage', 'viewer'), 403);
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function openSchedule(): void
    {
        abort_unless(Access::allows(auth()->user(), 'manage', 'admin'), 403);
        $this->reset(['sName', 'sScript', 'sMessage', 'sDevices', 'sGroup']);
        $this->sDate = now()->setTimezone(config('mgmt.alerts.timezone'))->addDay()->format('Y-m-d');
        $this->showSchedule = true;
    }

    public function saveSchedule(): void
    {
        $user = auth()->user();
        abort_unless(Access::allows($user, 'manage', 'admin'), 403);
        $this->validate([
            'sName' => ['required', 'string', 'max:160'],
            'sAction' => ['required', Rule::in(self::SCHEDULABLE)],
            'sFrequency' => ['required', Rule::in(['once', 'daily', 'weekly'])],
            'sTime' => ['required', 'regex:/^\d{2}:\d{2}$/'],
            'sWeekday' => ['integer', 'min:0', 'max:6'],
            'sDate' => ['required_if:sFrequency,once', 'nullable', 'date'],
        ]);
        abort_unless(Access::canRun($user, $this->sAction), 403);

        $params = match ($this->sAction) {
            'power.restart' => array_filter(['delay' => max(0, min(3600, $this->sDelay)), 'message' => trim($this->sMessage) ?: null], fn ($v) => $v !== null),
            'script.run' => ($s = MgmtScript::find($this->sScript)) ? DeviceManage::scriptParams($s->interpreter, $s->content, $s->timeout, $s->run_as) : null,
            default => [],
        };
        if ($params === null) {
            $this->addError('sScript', __('mgmt.pick_script'));

            return;
        }
        try {
            Actions::validate($this->sAction, $params);
        } catch (InvalidParams $e) {
            $this->addError('sAction', $e->getMessage());

            return;
        }

        $schedule = new MgmtSchedule([
            'name' => $this->sName, 'action' => $this->sAction, 'params' => $params, 'frequency' => $this->sFrequency,
            'time' => $this->sTime, 'weekday' => $this->sFrequency === 'weekly' ? $this->sWeekday : null,
            'device_group_id' => $this->sTarget === 'group' ? ($this->sGroup ?: null) : null,
            'device_ids' => $this->sTarget === 'devices' ? Device::query()->visibleTo($user)->whereIn('id', array_map('intval', $this->sDevices))->pluck('id')->all() : null,
            'enabled' => true, 'created_by' => $user->id,
        ]);
        $tz = (string) config('mgmt.alerts.timezone');
        $schedule->next_run_at = $this->sFrequency === 'once'
            ? \Illuminate\Support\Carbon::parse($this->sDate.' '.$this->sTime, $tz)->setTimezone(config('app.timezone'))
            : ScheduleService::nextRun($schedule, now());
        $schedule->save();
        ConsoleAudit::record('mgmt.schedule.save', "schedule {$schedule->name}: {$schedule->action} {$schedule->frequency} {$schedule->time}", 'mgmt_schedule', (string) $schedule->id);
        $this->showSchedule = false;
    }

    public function toggleSchedule(int $id): void
    {
        abort_unless(Access::allows(auth()->user(), 'manage', 'admin'), 403);
        $s = MgmtSchedule::findOrFail($id);
        $s->update(['enabled' => ! $s->enabled, 'next_run_at' => ! $s->enabled && $s->frequency !== 'once' ? ScheduleService::nextRun($s, now()) : $s->next_run_at]);
        ConsoleAudit::record('mgmt.schedule.save', "schedule {$s->name} ".($s->enabled ? 'enabled' : 'disabled'), 'mgmt_schedule', (string) $s->id);
    }

    public function deleteSchedule(int $id): void
    {
        abort_unless(Access::allows(auth()->user(), 'manage', 'admin'), 403);
        $s = MgmtSchedule::findOrFail($id);
        ConsoleAudit::record('mgmt.schedule.delete', "schedule {$s->name} deleted", 'mgmt_schedule', (string) $s->id);
        $s->delete();
    }

    public function render()
    {
        $user = auth()->user();
        $visible = Device::query()->visibleTo($user)->pluck('id');
        $batch = $this->batch !== '' ? MgmtJobBatch::where('ulid', $this->batch)->first() : null;

        return view('livewire.mgmt.jobs', [
            'batches' => MgmtJobBatch::whereHas('jobs', fn ($q) => $q->whereIn('device_id', $visible))->latest('id')->limit(10)->get(),
            'batchModel' => $batch,
            'batchJobs' => $batch ? MgmtJob::with('device')->where('batch_id', $batch->id)->whereIn('device_id', $visible)->orderByDesc('canary')->orderBy('id')->get() : collect(),
            'jobs' => MgmtJob::with('device')->whereIn('device_id', $visible)
                ->when($this->state !== '', fn ($q) => $q->where('state', $this->state))
                ->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q->where('action', 'like', '%'.$this->search.'%')->orWhere('ulid', $this->search)->orWhere('issuer_name', 'like', '%'.$this->search.'%')))
                ->orderByDesc('id')->paginate(25),
            'schedules' => MgmtSchedule::orderBy('next_run_at')->get(),
            'isAdmin' => Access::allows($user, 'manage', 'admin'),
            'groups' => DeviceGroup::orderBy('name')->get(),
            'devices' => Device::query()->visibleTo($user)->orderBy('hostname')->get(['id', 'hostname', 'alias', 'rustdesk_id']),
            'scripts' => MgmtScript::orderBy('name')->get(),
            'tz' => (string) config('mgmt.alerts.timezone'),
        ]);
    }
}
