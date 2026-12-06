<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Models\AgentJob;
use App\Models\Server;
use App\Models\Setting;
use App\Services\Backups\PanelBackups;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * G20: an administrator updates the panel to a new release from the panel.
 *
 * The panel runs four jobs on its own server, one after the other:
 *
 * 1. "check": the agent pulls the images of the release and checks their signatures and the
 *    migrations (CheckPanelUpdate).
 * 2. "backup": the agent makes a backup of the panel (BackupPanel), unless the administrator
 *    updates with no backup.
 * 3. "agent": the agent installs the agent of the release (UpdateAgent). Then the panel waits
 *    until the new agent reports ("wait_agent"). An agent that has the release already skips
 *    this stage.
 * 4. "panel": the new agent installs its own panel (UpdatePanel). If a step fails, the agent
 *    puts back the previous panel, and the previous agent when this update replaced it.
 *
 * No job restarts the agent in the middle of a step. The panel keeps the state of the update
 * in the setting "panel_update". The last job sends its result to the panel of the new release.
 */
final class PanelUpdates
{
    /** The setting with the state of the last update. */
    public const SETTING = 'panel_update';

    /** The time that the panel waits for the report of the new agent. */
    public const AGENT_MINUTES = 10;

    /**
     * A job of the stages "check", "backup" and "agent" continues the update only in this
     * time. A restore of a backup from before an update thus does not start the update again.
     */
    public const HOURS = 3;

    /** The action of the job of each stage. The stage "wait_agent" has no job. */
    private const ACTIONS = [
        'check' => AgentAction::CheckPanelUpdate,
        'backup' => AgentAction::BackupPanel,
        'agent' => AgentAction::UpdateAgent,
        'panel' => AgentAction::UpdatePanel,
    ];

    /** The start of the error of a stage that failed. */
    private const FAILURES = [
        'check' => 'The check of the update failed',
        'backup' => 'The backup before the update failed',
        'agent' => 'The update of the agent failed',
        // The error of the agent tells if it put back the previous panel and agent.
        'panel' => 'The update of the panel failed',
    ];

    /**
     * The jobs that change the panel server, its agent or the panel. An update does not start
     * while one of them is open, because each of them can restart the agent or the panel.
     */
    private const CONFLICTS = [
        AgentAction::CheckPanelUpdate,
        AgentAction::InstallHostUpdates,
        AgentAction::Reboot,
        AgentAction::UpdateAgent,
        AgentAction::UpdatePanel,
    ];

    /** The last update, or null. */
    public static function last(): ?array
    {
        $update = Setting::get(self::SETTING);

        return is_array($update) && isset($update['id'], $update['state'], $update['stage']) ? $update : null;
    }

    /** True while an update runs. */
    public static function active(): bool
    {
        return (self::last()['state'] ?? null) === 'running';
    }

    /** The values of an update for the API. */
    public static function present(?array $update): ?array
    {
        if ($update === null) {
            return null;
        }
        unset($update['agentFinishedAt']);

        return $update;
    }

    /** The answer of GET /v1/panel/update. */
    public static function overview(): array
    {
        return [
            'currentVersion' => ReleaseChecker::current(),
            'release' => ReleaseChecker::last(),
            'update' => self::present(self::last()),
            'backupUnavailable' => PanelBackups::unavailable(),
            'blocked' => self::blocked(),
        ];
    }

    /**
     * Why an update cannot start now, or null. The rule of the backup is not here: the
     * administrator can update with no backup.
     */
    public static function blocked(): ?string
    {
        if (ReleaseChecker::last()['version'] === null) {
            return 'No new release is available.';
        }
        if (self::active()) {
            return 'An update of the panel is in progress. Wait until it is complete.';
        }
        if (AgentRollouts::active()) {
            return 'An update of the agents is in progress. Wait until it is complete, or stop it.';
        }
        $server = PanelBackups::server();
        if (! $server) {
            return 'The panel has no agent on its own server.';
        }
        if (! in_array($server->state, Server::WORKING, true)) {
            return "The panel server {$server->name} is {$server->state}. Wait until it is healthy.";
        }
        $job = AgentJob::where('server_id', $server->id)->whereIn('action', array_map(fn (AgentAction $a) => $a->value, self::CONFLICTS))
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->oldest()->first();
        if ($job) {
            return "The panel server has a job that is not complete: {$job->title}. Wait until that job is complete.";
        }
        if (PanelBackups::busy()) {
            return 'A backup of the panel is in progress. Wait until it is complete.';
        }

        return null;
    }

    /**
     * Starts an update to the release of the last check. The administrator gives the version,
     * so that a check that found a different release in the meantime does not change it.
     *
     * @return array{0: array, 1: AgentJob} the update and the job of its first stage
     */
    public static function start(Request $request, string $version, bool $skipBackup): array
    {
        return Cache::lock('panel-update', 10)->block(5, function () use ($request, $version, $skipBackup) {
            $release = ReleaseChecker::last()['version'];
            if ($release !== null && ltrim($version, 'v') !== $release) {
                throw ValidationException::withMessages(['version' => "Release {$version} is not the available release. The available release is {$release}."]);
            }
            if ($reason = self::blocked()) {
                throw ValidationException::withMessages(['version' => $reason]);
            }
            if (! $skipBackup && ($reason = PanelBackups::unavailable())) {
                throw ValidationException::withMessages(['version' => "The panel cannot make a backup before the update: {$reason} Set the backup storage, or update with no backup."]);
            }
            $update = [
                'id' => (string) Str::ulid(),
                'fromVersion' => ReleaseChecker::current(),
                'toVersion' => $release,
                'state' => 'running',
                'stage' => 'check',
                'jobId' => null,
                'skipBackup' => $skipBackup,
                'agentReplaced' => false,
                'agentFinishedAt' => null,
                'error' => null,
                'startedAt' => now()->toIso8601String(),
                'finishedAt' => null,
            ];
            [$update, $job] = DB::transaction(function () use ($update, $release) {
                $job = app(JobDispatcher::class)->dispatch(PanelBackups::server(), AgentAction::CheckPanelUpdate, ['version' => $release], "Check the update of the panel to {$release}");
                $update['jobId'] = $job->id;
                Setting::put(self::SETTING, $update);

                return [$update, $job];
            });
            Audit::record($request, 'Started panel update', self::versions($update));

            return [$update, $job];
        });
    }

    /**
     * The hook of JobOutcome::finish: the job of the current stage ended. The caller holds the
     * transaction of the job, and JobDispatcher sends a new job after the commit.
     */
    public static function jobFinished(AgentJob $job, bool $succeeded, ?string $error): void
    {
        if (! in_array($job->action, self::ACTIONS, true)) {
            return;
        }
        self::change(function (array $update) use ($job, $succeeded, $error) {
            $stage = $update['stage'];
            if ($job->id !== $update['jobId'] || (self::ACTIONS[$stage] ?? null) !== $job->action) {
                return null;
            }
            // A restore of a backup from before an update has the update with the state
            // "running". Its jobs must not start the next stage, and the update must not stay
            // open for all time.
            if ($stage !== 'panel' && ! self::current($update)) {
                return self::failed($update, 'The update stopped, because the panel does not have version '.$update['fromVersion'].' or the update started more than '.self::HOURS.' hours ago. Start the update again.');
            }
            if (! $succeeded) {
                return self::failed($update, self::FAILURES[$stage].': '.($error ?? 'no error text'));
            }

            return match ($stage) {
                'check' => $update['skipBackup'] ? self::updateAgent($update) : self::backUp($update),
                'backup' => self::updateAgent($update),
                // The new agent reports when it starts (reported). JobOutcome sets the version
                // of the agent from the result of the job already, so that is not the sign.
                'agent' => [...$update, 'stage' => 'wait_agent', 'jobId' => null, 'agentFinishedAt' => now()->toIso8601String()],
                'panel' => self::done($update),
            };
        });
    }

    /**
     * The agent of the panel server reported. When the agent of the release starts, it
     * installs its own panel. AgentController::report calls this after it saves the report.
     */
    public static function reported(Server $server, string $agentVersion): void
    {
        if (! $server->local) {
            return;
        }
        self::change(fn (array $update) => $update['stage'] === 'wait_agent' && ltrim($agentVersion, 'v') === $update['toVersion']
            ? self::updatePanel($update, $server)
            : null);
    }

    /**
     * The update fails when the new agent does not report in 10 minutes. An update that runs
     * for more than 4 hours also fails: the panel fails each of its jobs after 3 hours, so the
     * update cannot continue. The rule does not apply in the stage "panel": the new panel can
     * operate already, and the job UpdatePanel gives the result. The panel fails that job after
     * 3 hours. The scheduler calls this each minute (CheckJobsAndServers).
     */
    public static function checkWaiting(): void
    {
        self::change(function (array $update) {
            if ($update['stage'] !== 'panel' && Carbon::parse($update['startedAt'] ?? '1970-01-01')->lt(now()->subHours(self::HOURS + 1))) {
                return self::failed($update, 'The update did not complete in '.(self::HOURS + 1).' hours. Start the update again.');
            }

            return $update['stage'] === 'wait_agent'
                && Carbon::parse($update['agentFinishedAt'] ?? $update['startedAt'])->lt(now()->subMinutes(self::AGENT_MINUTES))
                ? self::failed($update, "The agent of the panel server did not start with version {$update['toVersion']} in ".self::AGENT_MINUTES.' minutes. systemd can have put back the previous agent. The panel did not change.')
                : null;
        });
    }

    /**
     * Changes an update that runs. The function gives the changed update, or null for no
     * change. The lock of the setting makes sure that two events do not both change it.
     *
     * @param  callable(array): ?array  $change
     */
    private static function change(callable $change): void
    {
        // Most calls find no update that runs. They do not lock the setting.
        if (! self::active()) {
            return;
        }
        DB::transaction(function () use ($change) {
            $setting = Setting::lockForUpdate()->find(self::SETTING);
            $update = $setting?->value;
            if (! is_array($update) || ($update['state'] ?? null) !== 'running' || ! isset($update['stage'], $update['toVersion'])) {
                return;
            }
            $next = $change($update);
            if ($next !== null) {
                $setting->update(['value' => $next]);
            }
        });
    }

    /** True when the update is of the panel that operates now, and it is not old. */
    private static function current(array $update): bool
    {
        return ($update['fromVersion'] ?? null) === ReleaseChecker::current()
            && Carbon::parse($update['startedAt'] ?? '1970-01-01')->gt(now()->subHours(self::HOURS));
    }

    private static function backUp(array $update): array
    {
        if ($reason = PanelBackups::unavailable()) {
            return self::failed($update, self::FAILURES['backup'].': '.$reason);
        }
        $job = PanelBackups::start(app(JobDispatcher::class), 'update', "Back up the panel before the update to {$update['toVersion']}");

        return [...$update, 'stage' => 'backup', 'jobId' => $job->id];
    }

    /** Installs the agent of the release. An agent that has the release installs the panel at once. */
    private static function updateAgent(array $update): array
    {
        $server = PanelBackups::server();
        if (! $server) {
            return self::failed($update, self::FAILURES['agent'].': the panel has no agent on its own server.');
        }
        if (ltrim((string) $server->agent_version, 'v') === $update['toVersion']) {
            return self::updatePanel($update, $server);
        }
        $job = app(JobDispatcher::class)->dispatch($server, AgentAction::UpdateAgent, ['version' => $update['toVersion'], 'allowDowngrade' => false],
            "Update agent on {$server->name} to {$update['toVersion']}");

        return [...$update, 'stage' => 'agent', 'jobId' => $job->id, 'agentReplaced' => true];
    }

    /** The agent of the release installs its own panel. */
    private static function updatePanel(array $update, Server $server): array
    {
        $job = app(JobDispatcher::class)->dispatch($server, AgentAction::UpdatePanel, ['version' => $update['toVersion'], 'rollbackAgent' => (bool) $update['agentReplaced']],
            "Update the panel to {$update['toVersion']}");

        return [...$update, 'stage' => 'panel', 'jobId' => $job->id];
    }

    private static function done(array $update): array
    {
        Audit::system('Updated the panel', self::versions($update));

        return [...$update, 'state' => 'done', 'finishedAt' => now()->toIso8601String()];
    }

    private static function failed(array $update, string $error): array
    {
        Audit::system('Panel update failed', self::versions($update));

        return [...$update, 'state' => 'failed', 'error' => mb_substr($error, 0, 4000), 'finishedAt' => now()->toIso8601String()];
    }

    /** For example "0.4.0 to 0.5.0". */
    private static function versions(array $update): string
    {
        return "{$update['fromVersion']} to {$update['toVersion']}";
    }
}
