<?php

namespace App\Services\Backups;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Api\BackupController;
use App\Models\AgentJob;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\Website;
use App\Plans\Features\BackupsPerDay;
use App\Services\JobDispatcher;
use Illuminate\Support\Carbon;

/**
 * G18: the schedule of the website backups. A website has one scheduled backup each day at the
 * time of the backup policy, or more with the plan limit backupsPerDay: then also a backup at
 * each interval of 24 / backupsPerDay hours after the policy time. A website can leave out
 * paths from its backups, and an administrator or a reseller can turn off its scheduled
 * backups.
 */
final class BackupSchedule
{
    /** The largest number of excluded paths of a website (agent: maxBackupExcludes). */
    public const MAX_EXCLUDES = 20;

    /** The number of scheduled backups of the website each day. */
    public static function perDay(Website $website): int
    {
        $count = $website->plan ? $website->plan->limit('backupsPerDay') : 1;

        return in_array($count, BackupsPerDay::VALUES, true) ? $count : 1;
    }

    /**
     * The times (UTC, "HH:MM") of the scheduled backups with $perDay backups each day, from the
     * earliest time of the day.
     *
     * @return list<string>
     */
    public static function times(int $perDay): array
    {
        [$hour, $minute] = self::policyTime();
        $times = [];
        for ($i = 0; $i < $perDay; $i++) {
            $times[] = sprintf('%02d:%02d', ($hour + $i * intdiv(24, $perDay)) % 24, $minute);
        }
        sort($times);

        return $times;
    }

    /**
     * The paths that the backups of the website leave out.
     *
     * @return list<string>
     */
    public static function excludes(Website $website): array
    {
        return array_values($website->backup_excludes ?? []);
    }

    /**
     * The retention of the scheduled backups of a website (FR-902). A website with more than
     * one backup each day also keeps each backup of the last hours of the policy.
     *
     * @return array<string, int>
     */
    public static function retention(Website $website): array
    {
        $policy = BackupController::policy();
        $retention = ['daily' => (int) $policy['daily'], 'weekly' => (int) $policy['weekly'], 'monthly' => (int) $policy['monthly']];
        if (self::perDay($website) > 1 && (int) $policy['hourly'] > 0) {
            $retention['hourly'] = (int) $policy['hourly'];
        }

        return $retention;
    }

    /** @return array<string, mixed> The backup settings of a website in the API. */
    public static function present(Website $website): array
    {
        $perDay = self::perDay($website);

        return [
            'enabled' => $website->backups_enabled ?? true,
            'excludes' => self::excludes($website),
            'backupsPerDay' => $perDay,
            'times' => self::times($perDay),
        ];
    }

    /**
     * Starts the backups after the first backup of the day, when their time is due. The
     * scheduler runs RunBackups each minute. Each hour has one slot at the minute of the
     * policy time. The panel starts only the newest slot: after a stop of the scheduler, it
     * does not start the slots that it did not run.
     *
     * @return int The number of backups that it started.
     */
    public static function startDue(JobDispatcher $jobs, Carbon $now): int
    {
        [$hour, $minute] = self::policyTime();
        $slot = $now->copy()->startOfHour()->setMinute($minute);
        if ($slot->gt($now)) {
            $slot->subHour();
        }
        $last = Setting::get('backups_last_slot');
        if (is_string($last) && Carbon::parse($last)->gte($slot)) {
            return 0;
        }
        Setting::put('backups_last_slot', $slot->toIso8601String());

        // The hours after the policy time. The first backup of the day is the nightly backup.
        $after = (($slot->hour - $hour) % 24 + 24) % 24;
        if ($after === 0) {
            return 0;
        }
        $plans = Plan::all()->filter(function (Plan $plan) use ($after) {
            $perDay = $plan->limit('backupsPerDay');

            return $perDay > 1 && in_array($perDay, BackupsPerDay::VALUES, true) && $after % intdiv(24, $perDay) === 0;
        })->pluck('id');
        if ($plans->isEmpty()) {
            return 0;
        }

        $count = 0;
        $title = $slot->format('H:i');
        Website::with(['server', 'plan'])->whereIn('plan_id', $plans)->whereNull('staging_of')->where('backups_enabled', true)
            ->whereNotIn('status', [WebsiteStatus::Failed->value, WebsiteStatus::Moving->value])->orderBy('name')
            ->each(function (Website $website) use ($jobs, $title, &$count) {
                // A backup or a restore that did not end continues, and a database server that
                // moves to a different server has no backup (BackupController::refuseBusy).
                if (self::busy($website) || BackupController::movingServerOf($website)) {
                    return;
                }
                BackupController::start($jobs, $website, 'scheduled', "Backup of {$website->name} at {$title} UTC");
                $count++;
            });

        return $count;
    }

    /** True when a backup or a restore of the website is in progress. */
    private static function busy(Website $website): bool
    {
        return AgentJob::where('website_id', $website->id)->whereIn('action', [AgentAction::Backup->value, AgentAction::Restore->value])
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->exists();
    }

    /** @return array{int, int} The hour and the minute of the policy time. */
    private static function policyTime(): array
    {
        [$hour, $minute] = array_map('intval', explode(':', (string) BackupController::policy()['time']) + [0, 0]);

        return [$hour, $minute];
    }
}
