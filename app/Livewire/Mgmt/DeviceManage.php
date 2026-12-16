<?php

// Modified by GIA Consulting: GIA RD remote management, the device "Manage" tab.

namespace App\Livewire\Mgmt;

use App\Livewire\Mgmt\Concerns\CreatesJobs;
use App\Models\Device;
use App\Models\MgmtCatalogEntry;
use App\Models\MgmtDeviceToken;
use App\Models\MgmtFile;
use App\Models\MgmtJob;
use App\Models\MgmtPackage;
use App\Models\MgmtScript;
use App\Models\MgmtTelemetryHistory;
use App\Models\MgmtTelemetryLatest;
use App\Models\MgmtUpload;
use App\Services\Mgmt\Access;
use App\Services\Mgmt\Actions;
use App\Services\Mgmt\FileStore;
use App\Services\Mgmt\JobService;
use App\Services\Mgmt\Signer;
use App\Services\Mgmt\TokenService;
use App\Services\Mgmt\WakeOnLan;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Everything remote management offers for one device, embedded as the
 * "Manage" tab of the existing device page. Every mutator re-checks the
 * management level AND device visibility; nothing is trusted from the page.
 */
class DeviceManage extends Component
{
    use CreatesJobs, WithPagination;

    protected string $paginationTheme = 'bootstrap';

    public const PANELS = ['status', 'processes', 'services', 'logs', 'software', 'network', 'scripts', 'files', 'accounts', 'history'];

    #[Locked]
    public int $deviceId;

    public string $panel = 'status';

    /** Open confirm modal: power.restart | power.shutdown | session.logoff | user.message | wol.send | reset | pause | null */
    public ?string $modal = null;

    public int $delay = 60;

    public string $message = '';

    public string $title = '';

    public bool $force = false;

    public string $logoffUser = '';

    public int $wolRelay = 0;

    public ?int $expandedJob = null;

    // logs.query form
    public string $logSource = 'system';

    public string $logLevel = '';

    public int $logSince = 60;

    public int $logLimit = 100;

    public string $logUnit = '';

    public string $procFilter = '';

    public string $svcFilter = '';

    public string $swFilter = '';

    // scripts
    public int $scriptId = 0;

    public string $adhocInterpreter = 'powershell';

    public string $adhocContent = '';

    public int $adhocTimeout = 300;

    public string $adhocRunAs = 'system';

    // files
    public string $pushToken = '';

    public string $pushDest = '';

    public string $pullPath = '';

    public int $pullMaxMb = 25;

    // software
    public int $packageId = 0;

    public int $catalogId = 0;

    public string $uninstallKind = 'msi';

    public string $uninstallRef = '';

    /** Pending confirm for proc.kill / svc.control: [action, params] */
    #[Locked]
    public ?array $confirmAction = null;

    public function mount(int $deviceId): void
    {
        $user = auth()->user();
        abort_unless(Access::any($user), 403);
        $this->deviceId = $deviceId;
        $device = $this->device();
        $this->logSource = match ($device->platform()) {
            'windows' => 'system',
            'macos' => 'unified',
            default => 'journal',
        };
        $this->adhocInterpreter = $device->platform() === 'windows' ? 'powershell' : ($device->platform() === 'macos' ? 'zsh' : 'bash');
    }

    public function device(): Device
    {
        return Device::query()->visibleTo(auth()->user())->findOrFail($this->deviceId);
    }

    public function setPanel(string $panel): void
    {
        if ($panel === 'accounts' && auth()->user()?->is_admin !== true) {
            abort(403);
        }
        $this->panel = in_array($panel, self::PANELS, true) ? $panel : 'status';
        $this->resetPage();
    }

    // ------------------------------------------------------------ quick ----

    /** Parameterless actions straight from a button. */
    public function quick(string $action): void
    {
        abort_unless(in_array($action, ['status.refresh', 'agent.ping', 'session.lock', 'proc.list', 'svc.list', 'software.list', 'net.info'], true), 400);
        $this->issue($this->device(), $action, []);
    }

    public function openModal(string $which): void
    {
        abort_unless(in_array($which, ['power.restart', 'power.shutdown', 'session.logoff', 'user.message', 'wol.send', 'reset', 'pause'], true), 400);
        $device = $this->device();
        $this->modal = $which;
        $this->message = '';
        $this->title = '';
        $this->force = false;
        $this->logoffUser = '';
        if (in_array($which, ['power.restart', 'power.shutdown'], true)) {
            $this->delay = JobService::defaultPowerDelay($device);
        } elseif ($which === 'session.logoff') {
            $this->delay = JobService::defaultPowerDelay($device);
        } elseif ($which === 'wol.send') {
            $this->wolRelay = (int) (WakeOnLan::relaysFor($device, auth()->user())->first()['device']->id ?? 0);
        }
    }

    public function closeModal(): void
    {
        $this->modal = null;
        $this->confirmAction = null;
    }

    public function submitModal(): void
    {
        $device = $this->device();
        $which = $this->modal;
        $ok = match ($which) {
            'power.restart', 'power.shutdown' => $this->issue($device, $which, array_filter([
                'delay' => max(0, min(3600, $this->delay)),
                'message' => trim($this->message) ?: null,
                'force' => $this->force ?: null,
            ], fn ($v) => $v !== null)),
            'session.logoff' => $this->issue($device, 'session.logoff', array_filter([
                'user' => trim($this->logoffUser) ?: null,
                'delay' => max(0, min(600, $this->delay)),
                'message' => trim($this->message) ?: null,
            ], fn ($v) => $v !== null)),
            'user.message' => $this->issue($device, 'user.message', array_filter([
                'title' => trim($this->title) ?: null,
                'message' => $this->message,
            ], fn ($v) => $v !== null)),
            'wol.send' => $this->sendWol($device),
            'reset' => $this->resetToken($device),
            'pause' => $this->togglePause($device),
            default => false,
        };
        if ($ok) {
            $this->modal = null;
        }
    }

    private function sendWol(Device $target): bool
    {
        $user = auth()->user();
        $relay = WakeOnLan::relaysFor($target, $user)->firstWhere(fn ($r) => $r['device']->id === $this->wolRelay);
        if ($relay === null) {
            return $this->fail(__('mgmt.wol_no_relay'));
        }
        $macs = WakeOnLan::macsOf($target);
        if ($macs === []) {
            return $this->fail(__('mgmt.wol_no_mac'));
        }

        return $this->issue($relay['device'], 'wol.send', array_filter([
            'macs' => $macs,
            'broadcast' => $relay['broadcast'],
            'port' => 9,
        ]));
    }

    private function resetToken(Device $device): bool
    {
        $this->requireMgmt('manage', 'admin');
        $n = app(TokenService::class)->reset($device, auth()->user());

        return $this->ok(__('mgmt.token_reset_done', ['n' => $n]));
    }

    private function togglePause(Device $device): bool
    {
        $this->requireMgmt('manage', 'admin');
        $state = self::pauseState($device, MgmtTelemetryLatest::where('device_id', $device->id)->first());
        if ($state['pending'] !== null) {
            // A pause/resume is already on its way: a second click must not repeat or undo it blindly.
            return $this->fail(__('mgmt.pause_pending_wait'));
        }

        return $this->issue($device, 'agent.pause', ['paused' => ! $state['paused']]);
    }

    /**
     * Effective pause state, from the newest agent.pause job as soon as it reports (telemetry only
     * catches up on the agent's next post) and from telemetry otherwise.
     *
     * @return array{paused: bool, source: ?string, local: bool, by: ?string, at: ?Carbon, pending: ?bool}
     *                                                                                                     source: 'console' (paused by a console job) | 'local' (agent kill switch) | null;
     *                                                                                                     pending: the target state of an agent.pause job not yet finished, else null.
     */
    public static function pauseState(Device $device, ?MgmtTelemetryLatest $t): array
    {
        $job = MgmtJob::where('device_id', $device->id)->where('action', 'agent.pause')->latest('id')->first();
        $pending = $job && ! $job->isTerminal() ? (bool) ($job->params['paused'] ?? false) : null;
        $telemetryPaused = (bool) ($t?->mgmt_paused);
        $paused = $telemetryPaused;
        $local = false;
        $fromJob = $job && $job->state === 'succeeded';
        if ($fromJob) {
            $jobPaused = (bool) ($job->result['paused'] ?? $job->params['paused'] ?? false);
            $local = (bool) ($job->result['local_pause'] ?? false);
            // The job outcome wins until telemetry newer than it arrives.
            $jobAt = $job->last_report_at ?? $job->finished_at;
            if ($t === null || $t->received_at === null || ($jobAt !== null && $jobAt->gte($t->received_at))) {
                $paused = $jobPaused || $local;
            }
        }
        $source = null;
        if ($paused) {
            $source = $fromJob && (bool) ($job->result['paused'] ?? $job->params['paused'] ?? false) ? 'console' : 'local';
        }

        return ['paused' => $paused, 'source' => $source, 'local' => $local || $source === 'local',
            'by' => $source === 'console' ? $job->issuer_name : null, 'at' => $source === 'console' ? $job->finished_at : null,
            'pending' => $pending];
    }

    // -------------------------------------------------------- info panels --

    public function queryLogs(): void
    {
        $this->issue($this->device(), 'logs.query', array_filter([
            'source' => $this->logSource,
            'level' => $this->logLevel ?: null,
            'since_minutes' => max(1, min(1440, $this->logSince)),
            'limit' => max(1, min(500, $this->logLimit)),
            'unit' => trim($this->logUnit) ?: null,
        ], fn ($v) => $v !== null));
    }

    public function askKill(int $pid, string $name): void
    {
        $this->confirmAction = ['proc.kill', ['pid' => $pid, 'name' => mb_substr($name, 0, 256)]];
    }

    public function askService(string $name, string $op): void
    {
        abort_unless(in_array($op, ['start', 'stop', 'restart'], true), 400);
        $this->confirmAction = ['svc.control', ['name' => mb_substr($name, 0, 128), 'op' => $op]];
    }

    public function runConfirmed(): void
    {
        if ($this->confirmAction === null) {
            return;
        }
        [$action, $params] = $this->confirmAction;
        abort_unless(in_array($action, ['proc.kill', 'svc.control'], true), 400);
        $this->confirmAction = null;
        $this->issue($this->device(), $action, $params);
    }

    // ------------------------------------------------------------ scripts --

    public function runSavedScript(): void
    {
        $device = $this->device();
        $script = MgmtScript::find($this->scriptId);
        if ($script === null) {
            $this->fail(__('mgmt.pick_script'));

            return;
        }
        // Operator-safe scripts need scripts:operator; everything else scripts:admin.
        $need = $script->operator_safe && $script->min_level === 'operator' ? 'operator' : 'admin';
        if (! Access::allows(auth()->user(), 'scripts', $need)) {
            $this->fail(__('mgmt.not_permitted'));

            return;
        }
        $this->issue($device, 'script.run', self::scriptParams($script->interpreter, $script->content, $script->timeout, $script->run_as));
    }

    public function runAdhoc(): void
    {
        $this->requireMgmt('scripts', 'admin');
        $device = $this->device();
        if (trim($this->adhocContent) === '') {
            $this->fail(__('mgmt.script_empty'));

            return;
        }
        $params = self::scriptParams($this->adhocInterpreter, $this->adhocContent, max(1, min(3600, $this->adhocTimeout)), $this->adhocRunAs);
        $this->issue($device, 'script.run', $params, stepUp: true, descriptor: ['method' => 'replayAdhoc', 'args' => [$device->id, $params]]);
    }

    protected function replayAdhoc(int $deviceId, array $params): void
    {
        $this->requireMgmt('scripts', 'admin');
        $this->issue($this->visibleDevice($deviceId), 'script.run', $params, stepUp: true);
    }

    public static function scriptParams(string $interpreter, string $content, int $timeout, string $runAs): array
    {
        $content = str_replace("\r\n", "\n", $content);

        return [
            'interpreter' => $interpreter,
            'content_b64' => base64_encode($content),
            'sha256' => hash('sha256', $content),
            'timeout' => $timeout,
            'run_as' => in_array($runAs, ['system', 'user'], true) ? $runAs : 'system',
        ];
    }

    // -------------------------------------------------------------- files --

    public function pushFile(): void
    {
        $this->requireMgmt('manage', 'admin');
        $device = $this->device();
        $upload = MgmtUpload::where('token', $this->pushToken)->where('user_id', auth()->id())->where('purpose', 'file')->first();
        if ($upload === null) {
            $this->fail(__('mgmt.upload_first'));

            return;
        }
        $store = app(FileStore::class);
        try {
            $stored = $store->finish($upload, $store->filesRoot());
        } catch (\RuntimeException $e) {
            $this->fail($e->getMessage());

            return;
        }
        $dest = trim($this->pushDest);
        if ($dest === '' || str_ends_with($dest, '/') || str_ends_with($dest, '\\')) {
            $dest = rtrim($dest, '/\\').($device->platform() === 'windows' ? '\\' : '/').$stored['filename'];
        }
        $file = MgmtFile::create([
            'direction' => 'push', 'device_id' => $device->id, 'filename' => $stored['filename'],
            'remote_path' => mb_substr($dest, 0, 1024), 'size' => $stored['size'], 'sha256' => $stored['sha256'],
            'storage_path' => $stored['path'], 'created_by' => auth()->id(),
        ]);
        if ($this->issue($device, 'file.push', ['sha256' => $stored['sha256'], 'size' => $stored['size'], 'dest_path' => $dest])) {
            $file->update(['job_id' => $this->lastJob?->id]);
            $this->pushToken = '';
        } else {
            @unlink($stored['path']);
            $file->delete();
        }
    }

    public function pullFile(): void
    {
        $this->issue($this->device(), 'file.pull', [
            'path' => trim($this->pullPath),
            'max_bytes' => max(1, min(32, $this->pullMaxMb)) * 1024 * 1024, // nginx client_max_body_size 32m (PROTOCOL-NOTES)
        ]);
    }

    // ----------------------------------------------------------- software --

    public function installPackage(): void
    {
        $device = $this->device();
        $pkg = MgmtPackage::find($this->packageId);
        if ($pkg === null) {
            $this->fail(__('mgmt.pick_package'));

            return;
        }
        $this->issue($device, 'software.install', self::installParams($pkg));
    }

    public static function installParams(MgmtPackage $pkg): array
    {
        return array_filter([
            'package_id' => $pkg->id,
            'sha256' => $pkg->sha256,
            'size' => (int) $pkg->size,
            'kind' => $pkg->kind,
            'args' => $pkg->silent_args ?: null,
            'filename' => $pkg->filename,
        ], fn ($v) => $v !== null);
    }

    public function uninstallPackage(int $packageId): void
    {
        $pkg = MgmtPackage::findOrFail($packageId);
        $recipe = (array) ($pkg->uninstall ?? []);
        if ($recipe === []) {
            $this->fail(__('mgmt.no_uninstall_recipe'));

            return;
        }
        $this->issue($this->device(), 'software.uninstall', ['kind' => $pkg->kind] + $recipe);
    }

    public function uninstallManual(): void
    {
        $ref = trim($this->uninstallRef);
        $key = match (true) {
            (bool) preg_match(Actions::GUID_RE, $ref) => 'product_code',
            str_starts_with($ref, '/') && str_ends_with($ref, '.app') => 'app_path',
            in_array($this->uninstallKind, ['deb', 'rpm', 'pkg'], true) => 'pkg_id',
            default => 'uninstall_cmd',
        };
        $this->issue($this->device(), 'software.uninstall', ['kind' => $this->uninstallKind, $key => $ref]);
    }

    public function pkgmgr(string $op): void
    {
        abort_unless(in_array($op, ['install', 'uninstall'], true), 400);
        $entry = MgmtCatalogEntry::find($this->catalogId);
        if ($entry === null) {
            $this->fail(__('mgmt.pick_catalog'));

            return;
        }
        $this->issue($this->device(), 'pkgmgr.'.$op, ['manager' => $entry->manager, 'id' => $entry->package_ref]);
    }

    // ------------------------------------------------------------ history --

    public function toggleJob(int $id): void
    {
        $this->expandedJob = $this->expandedJob === $id ? null : $id;
    }

    public function cancelJob(int $id): void
    {
        $job = MgmtJob::where('device_id', $this->device()->id)->findOrFail($id);
        $user = auth()->user();
        abort_unless(Access::canRun($user, $job->action) || Access::allows($user, 'manage', 'admin'), 403);
        app(JobService::class)->cancel($job)
            ? $this->ok(__('mgmt.job_cancelled'))
            : $this->fail(__('mgmt.job_not_cancellable'));
    }

    protected function stepUpReplayable(): array
    {
        return ['replayIssue', 'replayAdhoc'];
    }

    public function placeholder(): string
    {
        return '<div class="text-muted p-3"><span class="spinner-border spinner-border-sm me-2" role="status"></span>'.e(__('mgmt.loading')).'</div>';
    }

    // ------------------------------------------------------------- render --

    public function render()
    {
        $device = $this->device();
        $user = auth()->user();
        $t = MgmtTelemetryLatest::where('device_id', $device->id)->first();
        $token = MgmtDeviceToken::where('device_id', $device->id)->active()->latest('id')->first();

        $latest = fn (string $action) => MgmtJob::where('device_id', $device->id)->where('action', $action)
            ->whereIn('state', ['succeeded'])->latest('id')->first();
        $pendingOf = fn (string $action) => MgmtJob::where('device_id', $device->id)->where('action', $action)
            ->whereNotIn('state', MgmtJob::TERMINAL_STATES)->exists();

        $data = [
            'device' => $device,
            't' => $t,
            'pause' => self::pauseState($device, $t),
            'token' => $token,
            'can' => [
                'view' => Access::allows($user, 'manage', 'viewer'),
                'operate' => Access::allows($user, 'manage', 'operator'),
                'admin' => Access::allows($user, 'manage', 'admin'),
                'scripts' => Access::allows($user, 'scripts', 'operator'),
                'scriptsAdmin' => Access::allows($user, 'scripts', 'admin'),
                'software' => Access::allows($user, 'software', 'operator'),
                'softwareAdmin' => Access::allows($user, 'software', 'admin'),
            ],
            'enabled' => JobService::enabled(),
            'signer' => app(Signer::class)->isConfigured(),
            'webclient' => (bool) config('cortendesk.native_webclient'),
            'superAdmin' => $user?->is_admin === true,
            'panelJob' => null,
            'pending' => false,
        ];

        $panelAction = [
            'processes' => 'proc.list', 'services' => 'svc.list', 'logs' => 'logs.query',
            'software' => 'software.list', 'network' => 'net.info',
        ][$this->panel] ?? null;
        if ($panelAction) {
            $data['panelJob'] = $latest($panelAction);
            $data['pending'] = $pendingOf($panelAction);
        }

        if ($this->panel === 'status') {
            $data['history'] = MgmtTelemetryHistory::where('device_id', $device->id)
                ->where('recorded_at', '>', now()->subDay())->orderBy('recorded_at')->get(['recorded_at', 'cpu_pct', 'mem_pct', 'disk_min_free_pct']);
        }
        if ($this->panel === 'history') {
            $data['jobs'] = MgmtJob::where('device_id', $device->id)->orderByDesc('id')->paginate(25);
        } else {
            $data['recent'] = MgmtJob::where('device_id', $device->id)->orderByDesc('id')->limit(5)->get();
        }
        if ($this->panel === 'scripts') {
            $data['scripts'] = MgmtScript::orderBy('name')->get();
        }
        if ($this->panel === 'files') {
            $data['files'] = MgmtFile::where('device_id', $device->id)->orderByDesc('id')->limit(20)->get();
        }
        if ($this->panel === 'software') {
            $platform = $device->platform();
            $data['packages'] = MgmtPackage::where('platform', $platform)->orderBy('name')->get();
            $data['catalog'] = MgmtCatalogEntry::orderBy('name')->get()->filter(fn ($e) => $e->platform() === $platform)->values();
        }
        if ($this->modal === 'wol.send') {
            $data['relays'] = WakeOnLan::relaysFor($device, $user);
            $data['macs'] = WakeOnLan::macsOf($device);
        }

        return view('livewire.mgmt.device-manage', $data);
    }
}
