<?php

// Modified by GIA Consulting: GIA RD remote management.

namespace App\Livewire\Mgmt\Concerns;

use App\Models\Device;
use App\Models\MgmtJob;
use App\Services\Mgmt\Access;
use App\Services\Mgmt\InvalidParams;
use App\Services\Mgmt\JobService;
use App\Services\Mgmt\StepUp;
use Livewire\Attributes\Locked;

/**
 * Job creation for Livewire screens: permission + visibility re-checked on
 * every call (the /livewire/update endpoint is reachable directly), step-up
 * where required, and a flash line for the result.
 *
 * Step-up: an action needing it stores a plain descriptor in
 * $stepUpPending and opens the modal; confirmStepUp() re-runs it.
 */
trait CreatesJobs
{
    /** The job the last successful issue() created (same request only). */
    protected ?MgmtJob $lastJob = null;

    public string $flash = '';

    public bool $flashOk = true;

    public bool $stepUpOpen = false;

    public string $stepUpPassword = '';

    public string $stepUpCode = '';

    public string $stepUpError = '';

    /**
     * Server-set replay descriptor. Locked: the browser may not rewrite it.
     *
     * @var array<string,mixed>|null
     */
    #[Locked]
    public ?array $stepUpPending = null;

    protected function requireMgmt(string $resource, string $level): void
    {
        abort_unless(Access::allows(auth()->user(), $resource, $level), 403);
    }

    protected function visibleDevice(int $id): Device
    {
        return Device::query()->visibleTo(auth()->user())->findOrFail($id);
    }

    /**
     * Create a job if allowed. $stepUp forces re-confirmation (ad-hoc script,
     * group-wide deploy); actions in Actions::STEP_UP always need it.
     *
     * @param  array<string,mixed>  $params
     * @param  array<string,mixed>  $descriptor  how to replay after step-up
     */
    protected function issue(Device $device, string $action, array $params, bool $stepUp = false, array $descriptor = []): bool
    {
        $user = auth()->user();
        if (! Access::canRun($user, $action) || ! Access::canSeeDevice($user, $device)) {
            return $this->fail(__('mgmt.not_permitted'));
        }
        if (($stepUp || in_array($action, \App\Services\Mgmt\Actions::STEP_UP, true)) && ! StepUp::fresh()) {
            $this->askStepUp($descriptor ?: ['method' => 'replayIssue', 'args' => [$device->id, $action, $params, $stepUp]]);

            return false;
        }

        try {
            $job = $this->lastJob = app(JobService::class)->create($device, $action, $params, $user);
        } catch (InvalidParams $e) {
            return $this->fail($e->getMessage());
        }

        $this->ok(__('mgmt.job_queued', ['action' => __('mgmt.action_'.str_replace('.', '_', $action)), 'id' => $job->ulid]));

        return true;
    }

    /** Replay target for a stored descriptor. Protected: never callable from the browser. */
    protected function replayIssue(int $deviceId, string $action, array $params, bool $stepUp): void
    {
        $this->issue($this->visibleDevice($deviceId), $action, $params, $stepUp);
    }

    protected function askStepUp(array $descriptor): void
    {
        $this->stepUpPending = $descriptor;
        $this->stepUpPassword = '';
        $this->stepUpCode = '';
        $this->stepUpError = '';
        $this->stepUpOpen = true;
    }

    public function confirmStepUp(): void
    {
        $user = auth()->user();
        $error = StepUp::confirm($user, $this->stepUpPassword, $this->stepUpCode);
        $this->stepUpPassword = '';
        $this->stepUpCode = '';
        if ($error !== null) {
            $this->stepUpError = $error;

            return;
        }
        $pending = $this->stepUpPending;
        $this->stepUpOpen = false;
        $this->stepUpPending = null;
        $this->stepUpError = '';

        // Only methods this component defines as step-up replays may run.
        $method = (string) ($pending['method'] ?? '');
        if ($pending !== null && in_array($method, $this->stepUpReplayable(), true)) {
            $this->{$method}(...array_values((array) ($pending['args'] ?? [])));
        }
    }

    public function cancelStepUp(): void
    {
        $this->stepUpOpen = false;
        $this->stepUpPending = null;
        $this->stepUpPassword = '';
        $this->stepUpCode = '';
    }

    /** @return array<int,string> */
    protected function stepUpReplayable(): array
    {
        return ['replayIssue'];
    }

    protected function ok(string $message): bool
    {
        $this->flash = $message;
        $this->flashOk = true;

        return true;
    }

    protected function fail(string $message): bool
    {
        $this->flash = $message;
        $this->flashOk = false;

        return false;
    }
}
