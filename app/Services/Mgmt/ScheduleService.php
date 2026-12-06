<?php

// Modified by GIA Consulting: GIA RD remote management, scheduled jobs (P3).

namespace App\Services\Mgmt;

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\MgmtSchedule;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Scheduled jobs: an action run once, daily or weekly at a local time
 * (config mgmt.alerts.timezone) against chosen devices or a device group.
 * Runs as its creator, re-checking that user's permission and device
 * visibility at run time, so a demoted or disabled user's schedules stop.
 */
class ScheduleService
{
    public function __construct(private JobService $jobs) {}

    public function runDue(): int
    {
        $ran = 0;
        MgmtSchedule::where('enabled', true)->whereNotNull('next_run_at')->where('next_run_at', '<=', now())
            ->orderBy('next_run_at')->limit(50)->get()
            ->each(function (MgmtSchedule $s) use (&$ran) {
                $this->run($s);
                $ran++;
            });

        return $ran;
    }

    public function run(MgmtSchedule $s): void
    {
        $user = $s->created_by ? User::find($s->created_by) : null;
        $s->last_run_at = now();
        $s->next_run_at = self::nextRun($s, now());
        if ($s->frequency === 'once') {
            $s->enabled = false;
        }
        $s->save();

        if ($user === null || ! $user->is_active || ! Access::canRun($user, $s->action)) {
            ConsoleAudit::system('mgmt.schedule.skip', "schedule {$s->name}: owner missing or no longer permitted", 'mgmt_schedule', (string) $s->id);

            return;
        }

        $q = Device::query()->visibleTo($user);
        $devices = $s->device_group_id
            ? $q->where('device_group_id', $s->device_group_id)->get()
            : $q->whereIn('id', (array) $s->device_ids)->get();

        $result = $this->jobs->createBatch($devices, $s->action, (array) $s->params, $user,
            'Schedule: '.$s->name, $s->device_group_id ? 'group '.$s->device_group_id : count($devices).' device(s)');
        ConsoleAudit::system('mgmt.schedule.run', "schedule {$s->name}: {$result['created']} job(s), batch {$result['batch']->ulid}", 'mgmt_schedule', (string) $s->id);
    }

    public static function nextRun(MgmtSchedule $s, Carbon $after): ?Carbon
    {
        if ($s->frequency === 'once') {
            return null;
        }
        $tz = (string) config('mgmt.alerts.timezone', 'Australia/Melbourne');
        [$h, $m] = array_map('intval', explode(':', $s->time ?: '03:00') + [1 => 0]);
        $local = $after->copy()->setTimezone($tz)->setTime($h, $m);
        if ($s->frequency === 'weekly') {
            $local = $local->copy()->next((int) ($s->weekday ?? 0))->setTime($h, $m);
            if ($local->copy()->subWeek()->gt($after)) {
                $local = $local->subWeek();
            }
        } elseif ($local->lte($after)) {
            $local->addDay();
        }

        return $local->setTimezone(config('app.timezone', 'UTC'));
    }
}
