<?php

// Modified by GIA Consulting: GIA RD remote management, alert rules and history.

namespace App\Livewire\Mgmt;

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\MgmtAlertEvent;
use App\Models\MgmtAlertRule;
use App\Services\Mgmt\Access;
use App\Services\Mgmt\AlertService;
use App\Services\Mgmt\Mail\AlertMail;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Rules are global (an administrator's view of the fleet), so editing them
 * is manage:admin. The history is filtered to devices the viewer can see.
 */
class Alerts extends Component
{
    use WithPagination;

    protected string $paginationTheme = 'bootstrap';

    public bool $showForm = false;

    #[Locked]
    public ?int $editing = null;

    public string $name = '';

    public string $type = 'offline';

    public string $scope = 'global';

    public int $groupId = 0;

    public int $deviceId = 0;

    public int $minutes = 10;

    public float $threshold = 10;

    public string $services = '';

    public string $match = '';

    public string $logSource = '';

    public string $logLevel = 'error';

    public string $recipients = '';

    public bool $enabled = true;

    public bool $notifyRecovery = true;

    public bool $digest = false;

    public string $quietStart = '';

    public string $quietEnd = '';

    public string $filter = 'open';

    public string $flash = '';

    public bool $flashOk = true;

    public function mount(): void
    {
        abort_unless(Access::allows(auth()->user(), 'manage', 'viewer'), 403);
    }

    private function admin(): void
    {
        abort_unless(Access::allows(auth()->user(), 'manage', 'admin'), 403);
    }

    public function create(): void
    {
        $this->admin();
        $this->reset(['editing', 'name', 'services', 'match', 'logSource', 'recipients', 'quietStart', 'quietEnd', 'groupId', 'deviceId', 'digest']);
        $this->type = 'offline';
        $this->scope = 'global';
        $this->enabled = true;
        $this->notifyRecovery = true;
        $this->updatedType('offline');
        $this->showForm = true;
    }

    public function updatedType(string $type): void
    {
        [$this->minutes, $this->threshold] = match ($type) {
            'offline' => [(int) config('mgmt.alerts.offline_minutes'), 0],
            'disk_low' => [0, (float) config('mgmt.alerts.disk_free_pct')],
            'cpu_high' => [(int) config('mgmt.alerts.sustained_minutes'), (float) config('mgmt.alerts.cpu_pct')],
            'mem_high' => [(int) config('mgmt.alerts.sustained_minutes'), (float) config('mgmt.alerts.mem_pct')],
            default => [0, 0],
        };
        if (in_array($type, AlertService::ONE_SHOT, true)) {
            $this->notifyRecovery = false;
        }
    }

    public function edit(int $id): void
    {
        $this->admin();
        $r = MgmtAlertRule::findOrFail($id);
        $this->editing = $r->id;
        $this->name = $r->name;
        $this->type = $r->type;
        $this->scope = $r->scope;
        $this->groupId = (int) $r->device_group_id;
        $this->deviceId = (int) $r->device_id;
        $this->minutes = (int) $r->param('minutes', 0);
        $this->threshold = (float) $r->param('free_pct', $r->param('pct', 0));
        $this->services = implode(', ', (array) $r->param('services', []));
        $this->match = (string) $r->param('match', '');
        $this->logSource = (string) $r->param('source', '');
        $this->logLevel = (string) $r->param('level', 'error');
        $this->recipients = (string) $r->recipients;
        $this->enabled = $r->enabled;
        $this->notifyRecovery = $r->notify_recovery;
        $this->digest = $r->digest;
        $this->quietStart = (string) $r->quiet_start;
        $this->quietEnd = (string) $r->quiet_end;
        $this->showForm = true;
    }

    public function save(): void
    {
        $this->admin();
        $this->validate([
            'name' => ['required', 'string', 'max:160'],
            'type' => ['required', Rule::in(MgmtAlertRule::TYPES)],
            'scope' => ['required', Rule::in(['global', 'group', 'device'])],
            'groupId' => ['required_if:scope,group', 'integer'],
            'deviceId' => ['required_if:scope,device', 'integer'],
            'minutes' => ['integer', 'min:0', 'max:10080'],
            'threshold' => ['numeric', 'min:0', 'max:100'],
            'services' => ['nullable', 'string', 'max:1000'],
            'match' => ['nullable', 'string', 'max:200'],
            'logSource' => ['nullable', Rule::in(['', 'system', 'application', 'security', 'journal', 'unified'])],
            'logLevel' => ['nullable', Rule::in(['', 'critical', 'error', 'warning', 'info'])],
            'recipients' => ['nullable', 'string', 'max:1000'],
            'quietStart' => ['nullable', 'regex:/^\d{2}:\d{2}$/'],
            'quietEnd' => ['nullable', 'regex:/^\d{2}:\d{2}$/'],
        ]);
        foreach (preg_split('/[,;\s]+/', $this->recipients, -1, PREG_SPLIT_NO_EMPTY) as $addr) {
            if (! filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                $this->addError('recipients', __('mgmt.bad_email', ['email' => $addr]));

                return;
            }
        }
        $user = auth()->user();
        if ($this->scope === 'device') {
            abort_unless(Device::query()->visibleTo($user)->whereKey($this->deviceId)->exists(), 403);
        }
        if ($this->scope === 'group') {
            abort_unless(DeviceGroup::whereKey($this->groupId)->exists() && ($user->is_admin || in_array($this->groupId, $user->accessibleDeviceGroupIds(), true)), 403);
        }

        $params = match ($this->type) {
            'offline' => ['minutes' => max(1, $this->minutes)],
            'disk_low' => ['free_pct' => $this->threshold],
            'cpu_high', 'mem_high' => ['pct' => $this->threshold, 'minutes' => max(1, $this->minutes)],
            'service_stopped' => ['services' => array_values(array_filter(array_map('trim', explode(',', $this->services))))],
            'event_log_match' => array_filter(['match' => trim($this->match), 'source' => $this->logSource ?: null, 'level' => $this->logLevel ?: null]),
            default => [],
        };

        $rule = MgmtAlertRule::updateOrCreate(['id' => $this->editing], [
            'name' => $this->name, 'type' => $this->type, 'scope' => $this->scope,
            'device_group_id' => $this->scope === 'group' ? $this->groupId : null,
            'device_id' => $this->scope === 'device' ? $this->deviceId : null,
            'params' => $params, 'recipients' => trim($this->recipients) ?: null, 'enabled' => $this->enabled,
            'notify_recovery' => $this->notifyRecovery, 'digest' => $this->digest,
            'quiet_start' => $this->quietStart ?: null, 'quiet_end' => $this->quietEnd ?: null,
        ] + ($this->editing ? [] : ['created_by' => $user->id]));
        ConsoleAudit::record('mgmt.alert_rule.save', "alert rule {$rule->name} ({$rule->type}, {$rule->scope}) ".($this->editing ? 'updated' : 'created'), 'mgmt_alert_rule', (string) $rule->id);
        $this->showForm = false;
    }

    public function delete(int $id): void
    {
        $this->admin();
        $r = MgmtAlertRule::findOrFail($id);
        ConsoleAudit::record('mgmt.alert_rule.delete', "alert rule {$r->name} deleted", 'mgmt_alert_rule', (string) $r->id);
        $r->delete();
    }

    public function toggle(int $id): void
    {
        $this->admin();
        $r = MgmtAlertRule::findOrFail($id);
        $r->update(['enabled' => ! $r->enabled]);
        ConsoleAudit::record('mgmt.alert_rule.save', "alert rule {$r->name} ".($r->enabled ? 'enabled' : 'disabled'), 'mgmt_alert_rule', (string) $r->id);
    }

    public function testMail(int $id): void
    {
        $this->admin();
        $rule = MgmtAlertRule::findOrFail($id);
        $device = $rule->device ?? Device::query()->visibleTo(auth()->user())->first();
        $event = new MgmtAlertEvent(['rule_id' => $rule->id, 'type' => $rule->type, 'state' => 'open', 'value' => 'test',
            'message' => __('mgmt.test_alert_message'), 'opened_at' => now()]);
        $event->setRelation('device', $device);
        $ok = app(AlertService::class)->mail($rule, new AlertMail($event, $rule, false));
        ConsoleAudit::record('mgmt.alert_rule.test', "test email for alert rule {$rule->name}", 'mgmt_alert_rule', (string) $rule->id);
        $this->flashOk = $ok;
        $this->flash = $ok ? __('mgmt.test_sent')
            : (app(AlertService::class)->mailDeliveryOn() ? __('mgmt.test_failed') : __('mgmt.test_failed_mail_off'));
    }

    private function event(int $id): MgmtAlertEvent
    {
        abort_unless(Access::allows(auth()->user(), 'manage', 'operator'), 403);
        $e = MgmtAlertEvent::findOrFail($id);
        abort_unless($e->device_id === null || Access::canSeeDevice(auth()->user(), (int) $e->device_id), 404);

        return $e;
    }

    public function acknowledge(int $id): void
    {
        app(AlertService::class)->acknowledge($this->event($id), auth()->user());
    }

    public function snooze(int $id, int $minutes): void
    {
        app(AlertService::class)->snooze($this->event($id), $minutes);
    }

    public function render()
    {
        $user = auth()->user();
        $visible = Device::query()->visibleTo($user)->pluck('id');

        return view('livewire.mgmt.alerts', [
            'rules' => MgmtAlertRule::with(['group', 'device'])->orderBy('name')->get(),
            'events' => MgmtAlertEvent::with(['rule', 'device'])
                ->where(fn ($q) => $q->whereNull('device_id')->orWhereIn('device_id', $visible))
                ->when($this->filter === 'open', fn ($q) => $q->where('state', 'open'))
                ->orderByDesc('opened_at')->paginate(25),
            'isAdmin' => Access::allows($user, 'manage', 'admin'),
            'canAct' => Access::allows($user, 'manage', 'operator'),
            'groups' => DeviceGroup::orderBy('name')->get(),
            'devices' => Device::query()->visibleTo($user)->orderBy('hostname')->get(['id', 'hostname', 'alias', 'rustdesk_id']),
            'svc' => app(AlertService::class),
            'mailOff' => ! app(AlertService::class)->mailDeliveryOn(),
        ]);
    }
}
