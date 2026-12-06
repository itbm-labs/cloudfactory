<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\AgentRolloutState;
use App\Enums\JobState;
use App\Exceptions\StateChangeNotAllowed;
use App\Models\AgentJob;
use App\Models\AgentRollout;
use App\Models\Rollout;
use App\Models\Server;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * G20: the update of the agents of the servers to the agent version of the panel, in the stages
 * of a rollout (Rollout::STAGES): one server first, then 10%, 50% and all servers. A stage
 * starts when each server of the earlier stages has the new agent.
 *
 * The update of a server is complete when the new agent reports its version, not when the job
 * ends: the job ends before the agent starts again, and systemd puts back the previous agent
 * when the new agent does not start. A failure pauses the rollout. An administrator then
 * decides: resume tries the failed servers again, and stop ends the rollout. A server that is
 * not in the panel now, or is lost, is skipped: it does not pause the rollout.
 *
 * The panel server is not in the rollout: an update of the panel installs its agent.
 */
class AgentRollouts
{
    /** The minutes that the panel waits for the report of the new agent after the job. */
    public const AGENT_MINUTES = 10;

    /** The states of a server that has a job or waits for the report of its new agent. */
    private const BUSY = ['updating', 'waiting'];

    /** The rollout that can continue, or null. Only one exists at a time. */
    public static function current(): ?AgentRollout
    {
        return self::newest(AgentRollout::whereIn('state', AgentRolloutState::activeValues()));
    }

    /** The last rollout, also when it is complete, or null. */
    public static function last(): ?AgentRollout
    {
        return self::newest(AgentRollout::query());
    }

    /**
     * The newest rollout of the query. The time has whole seconds only, so the ULID, which has
     * milliseconds, puts two rollouts of the same second in sequence.
     *
     * @param  Builder<AgentRollout>  $query
     */
    private static function newest($query): ?AgentRollout
    {
        return $query->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /** True while a rollout can continue. */
    public static function active(): bool
    {
        return self::current() !== null;
    }

    /** The agent version of the panel: the version that each agent gets. */
    public static function version(): string
    {
        return ltrim((string) config('cloudfactory.agent.latest_version'), 'v');
    }

    /**
     * The servers that the rollout updates: each server apart from the panel server that is
     * healthy or degraded and has an older agent. The server with the fewest websites comes
     * first, so that a failure of the first stage has the smallest effect.
     *
     * @return list<Server>
     */
    public static function outdated(): array
    {
        $version = self::version();

        return Server::where('local', false)->whereNotNull('agent_version')->withCount('websites')
            ->orderBy('websites_count')->orderBy('name')->get()
            ->filter(fn (Server $s) => version_compare(ltrim($s->agent_version, 'v'), $version, '<'))
            ->values()->all();
    }

    /** The answer of GET /v1/agent-rollout. */
    public static function overview(): array
    {
        $outdated = self::outdated();

        return [
            'version' => self::version(),
            'outdated' => array_map(fn (Server $s) => [
                'id' => $s->id, 'name' => $s->name, 'agentVersion' => $s->agent_version, 'state' => $s->state,
                'inRollout' => in_array($s->state, Server::WORKING, true),
            ], $outdated),
            'rollout' => ($last = self::last()) ? self::present($last) : null,
            'blocked' => self::blocked($outdated),
        ];
    }

    /**
     * Why a rollout cannot start now, or null.
     *
     * @param  list<Server>|null  $outdated
     */
    public static function blocked(?array $outdated = null): ?string
    {
        if (self::active()) {
            return 'An update of the agents is in progress. Wait until it is complete, or stop it.';
        }
        if (PanelUpdates::active()) {
            return 'The panel updates itself. Wait until the update is complete.';
        }
        $outdated ??= self::outdated();
        if ($outdated === []) {
            return 'Each server has agent version '.self::version().' or later.';
        }
        if (! array_filter($outdated, fn (Server $s) => in_array($s->state, Server::WORKING, true))) {
            return 'No server with an older agent is healthy or degraded.';
        }

        return null;
    }

    /** The values of a rollout for the API. */
    public static function present(AgentRollout $r): array
    {
        $count = fn (string $state) => count(array_filter($r->servers, fn (array $s) => $s['state'] === $state));

        return [
            'id' => $r->id,
            'toVersion' => $r->to_version,
            'state' => $r->state->value,
            'stages' => array_map(fn (array $stage, int $i) => [
                'name' => $stage['name'],
                'servers' => $r->stage_sizes[$i] ?? $r->stageTarget($i),
                'state' => $i < $r->stage || $r->state === AgentRolloutState::Done ? 'done' : ($i === $r->stage ? 'in_progress' : 'waiting'),
            ], Rollout::STAGES, array_keys(Rollout::STAGES)),
            'servers' => array_map(fn (array $s) => [
                'id' => $s['id'], 'name' => $s['name'], 'fromVersion' => $s['fromVersion'], 'state' => $s['state'],
                'jobId' => $s['jobId'], 'error' => $s['error'],
            ], $r->servers),
            'updated' => $count('done'),
            'failed' => $count('failed'),
            'startedAt' => $r->created_at?->toIso8601String(),
            'finishedAt' => ! $r->active() ? $r->updated_at?->toIso8601String() : null,
        ];
    }

    /**
     * Starts a rollout to the agent version of the panel.
     *
     * @throws ValidationException when a rollout cannot start
     */
    public static function start(): AgentRollout
    {
        return Cache::lock('agent-rollout', 10)->block(5, function () {
            if ($reason = self::blocked()) {
                throw ValidationException::withMessages(['rollout' => $reason]);
            }
            $servers = array_values(array_filter(self::outdated(), fn (Server $s) => in_array($s->state, Server::WORKING, true)));

            return DB::transaction(function () use ($servers) {
                $rollout = AgentRollout::create([
                    'to_version' => self::version(),
                    'state' => AgentRolloutState::Running,
                    'stage' => 0,
                    'servers' => array_map(fn (Server $s) => [
                        'id' => $s->id, 'name' => $s->name, 'fromVersion' => ltrim($s->agent_version, 'v'),
                        'state' => 'pending', 'jobId' => null, 'at' => null, 'error' => null,
                    ], $servers),
                ]);
                self::startStage($rollout);

                return $rollout->fresh();
            });
        });
    }

    /** @throws StateChangeNotAllowed when the rollout does not run */
    public static function pause(AgentRollout $rollout): AgentRollout
    {
        return self::locked($rollout, fn (AgentRollout $r) => $r->changeTo(AgentRolloutState::Paused));
    }

    /**
     * Continues a paused rollout. The servers that failed get the update again.
     *
     * @throws StateChangeNotAllowed when the rollout is not paused
     */
    public static function resume(AgentRollout $rollout): AgentRollout
    {
        return self::locked($rollout, function (AgentRollout $r) {
            $r->servers = array_map(fn (array $s) => $s['state'] === 'failed' ? [...$s, 'state' => 'pending', 'jobId' => null, 'at' => null, 'error' => null] : $s, $r->servers);
            $r->changeTo(AgentRolloutState::Running);
            if (! self::busy($r)) {
                self::startStage($r);
            }
        });
    }

    /**
     * Ends a rollout. The servers that did not start keep their agent. A server that has a job
     * now completes its update, because the panel cannot know if the agent has the job: only the
     * job of an offline server waits in the panel (SendJobToAgent), and that job does not run.
     *
     * @throws StateChangeNotAllowed when the rollout is complete or stopped
     */
    public static function stop(AgentRollout $rollout): AgentRollout
    {
        $r = self::locked($rollout, fn (AgentRollout $r) => $r->changeTo(AgentRolloutState::Stopped));
        // After the commit of the rollout. JobOutcome::finish locks the job and then the rollout
        // (jobFinished), so a lock of the rollout here first could make a deadlock.
        $outcome = app(JobOutcome::class);
        foreach (array_filter(array_column($r->servers, 'jobId')) as $id) {
            $job = AgentJob::with('server')->find($id);
            if ($job && $job->state === JobState::Queued && $job->resent_at === null && in_array($job->server?->state, Server::DOWN, true)) {
                $outcome->finish($job, JobState::Failed, 'Stopped with the update of the agents.');
            }
        }

        return $r;
    }

    /**
     * The result of a job UpdateAgent of a rollout. JobOutcome calls this. A job that succeeded
     * waits for the report of the new agent.
     */
    public static function jobFinished(AgentJob $job, bool $succeeded, ?string $error): void
    {
        if ($job->action !== AgentAction::UpdateAgent) {
            return;
        }
        self::change(function (AgentRollout $r) use ($job, $succeeded, $error) {
            $i = self::find($r, fn (array $s) => $s['jobId'] === $job->id && in_array($s['state'], self::BUSY, true));
            if ($i === null) {
                return false;
            }
            // The panel saves the version of the result of the job before the new agent starts
            // (JobOutcome), so only the report of the new agent completes the server.
            if ($succeeded) {
                self::set($r, $i, 'waiting');
            } elseif ($reason = self::skipReason(Server::find($job->server_id))) {
                // For example, a recovery fails the jobs of the server that it makes lost.
                self::set($r, $i, 'skipped', $reason);
            } else {
                self::fail($r, $i, $error ?? 'The update of the agent failed.');
            }

            return true;
        });
    }

    /** The agent of a server reported. AgentController::report calls this after it saves the report. */
    public static function reported(Server $server, string $agentVersion): void
    {
        if ($server->local) {
            return;
        }
        self::change(function (AgentRollout $r) use ($server, $agentVersion) {
            $i = self::find($r, fn (array $s) => $s['id'] === $server->id && in_array($s['state'], self::BUSY, true));
            // A newer agent is complete too, for example after an update of one server by hand.
            if ($i === null || version_compare(ltrim($agentVersion, 'v'), $r->to_version, '<')) {
                return false;
            }
            self::set($r, $i, 'done');

            return true;
        });
    }

    /**
     * A server whose new agent does not report in 10 minutes fails. A server that is not in the
     * panel now, or is lost, is skipped. A server whose job is not in the panel now fails, for
     * example after a removal of its jobs. The scheduler calls this each minute
     * (CheckJobsAndServers).
     */
    public static function checkWaiting(): void
    {
        self::change(function (AgentRollout $r) {
            $changed = false;
            foreach ($r->servers as $i => $s) {
                if (! in_array($s['state'], self::BUSY, true)) {
                    continue;
                }
                $server = Server::find($s['id']);
                if ($reason = self::skipReason($server)) {
                    self::set($r, $i, 'skipped', $reason);
                    $changed = true;

                    continue;
                }
                if ($s['state'] === 'updating') {
                    $job = $s['jobId'] ? AgentJob::find($s['jobId']) : null;
                    if (! $job) {
                        self::fail($r, $i, 'The job of the update is not in the panel now.');
                        $changed = true;
                    } elseif ($job->state === JobState::Succeeded) {
                        // The result came when the rollout did not see it. The new agent reports next.
                        self::set($r, $i, 'waiting');
                        $changed = true;
                    } elseif ($job->state === JobState::Failed) {
                        self::fail($r, $i, $job->error ?? 'The update of the agent failed.');
                        $changed = true;
                    }

                    continue;
                }
                if ($s['at'] !== null && now()->subMinutes(self::AGENT_MINUTES)->gt($s['at'])) {
                    self::fail($r, $i, "The agent did not start with version {$r->to_version} in ".self::AGENT_MINUTES.' minutes. systemd can have put back the previous agent.');
                    $changed = true;
                }
            }

            return $changed;
        });
    }

    /**
     * Changes the rollout that can continue, with a row lock. After a change, the next servers
     * of a running rollout start when no server is busy.
     *
     * @param  callable(AgentRollout): bool  $change  true when it changed the rollout
     */
    private static function change(callable $change): void
    {
        // Most calls find no rollout. They do not lock.
        if (! ($current = self::current())) {
            return;
        }
        DB::transaction(function () use ($current, $change) {
            $r = AgentRollout::lockForUpdate()->find($current->id);
            if (! $r || ! $r->active() || ! $change($r)) {
                return;
            }
            $r->save();
            if ($r->state === AgentRolloutState::Running && ! self::busy($r)) {
                self::advance($r);
            }
        });
    }

    /**
     * Does an action of an administrator on a rollout, with a row lock.
     *
     * @param  callable(AgentRollout): void  $change
     */
    private static function locked(AgentRollout $rollout, callable $change): AgentRollout
    {
        return DB::transaction(function () use ($rollout, $change) {
            $r = AgentRollout::lockForUpdate()->findOrFail($rollout->id);
            $change($r);
            $r->save();

            return $r->fresh();
        });
    }

    /**
     * Why the rollout skips a server, or null. A server that is not in the panel, or is lost,
     * does not report again, so the rollout does not wait for it.
     */
    private static function skipReason(?Server $server): ?string
    {
        return match (true) {
            $server === null => 'The server is not in the panel now.',
            $server->state === 'lost' => 'The server is lost.',
            default => null,
        };
    }

    /** A failure pauses a running rollout. */
    private static function fail(AgentRollout $r, int $i, string $error): void
    {
        self::set($r, $i, 'failed', mb_substr($error, 0, 2000));
        if ($r->state === AgentRolloutState::Running) {
            $r->state = AgentRolloutState::Paused;
        }
    }

    private static function set(AgentRollout $r, int $i, string $state, ?string $error = null, ?string $jobId = null): void
    {
        $servers = $r->servers;
        $servers[$i] = [...$servers[$i], 'state' => $state, 'at' => now()->toIso8601String(), 'error' => $error, 'jobId' => $jobId ?? $servers[$i]['jobId']];
        $r->servers = $servers;
    }

    /** @param callable(array): bool $match */
    private static function find(AgentRollout $r, callable $match): ?int
    {
        foreach ($r->servers as $i => $s) {
            if ($match($s)) {
                return $i;
            }
        }

        return null;
    }

    /** Keeps the number of servers of the stage that is complete now. */
    private static function keepStageSize(AgentRollout $r): void
    {
        $r->stage_sizes = [...($r->stage_sizes ?? []), $r->stage => $r->stageTarget($r->stage)];
    }

    /** The number of servers that have a job, the new agent or a failure. */
    private static function handled(AgentRollout $r): int
    {
        return count(array_filter($r->servers, fn (array $s) => ! in_array($s['state'], ['pending', 'skipped'], true)));
    }

    private static function busy(AgentRollout $r): bool
    {
        return self::find($r, fn (array $s) => in_array($s['state'], self::BUSY, true)) !== null;
    }

    private static function hasVersion(Server $server, string $version): bool
    {
        return $server->agent_version !== null && version_compare(ltrim($server->agent_version, 'v'), $version, '>=');
    }

    /**
     * Starts the next stage, or ends the rollout when no server waits for its stage. A skipped
     * server does not count toward a stage, so the next server takes its place.
     */
    private static function advance(AgentRollout $r): void
    {
        if (self::find($r, fn (array $s) => $s['state'] === 'pending') === null) {
            // A failed server pauses the rollout, so here each server has the new agent or was
            // skipped.
            self::keepStageSize($r);
            $r->changeTo(AgentRolloutState::Done);
            $r->save();

            return;
        }
        if (self::handled($r) >= $r->stageTarget($r->stage) && $r->stage < count(Rollout::STAGES) - 1) {
            self::keepStageSize($r);
            $r->stage++;
        }
        self::startStage($r);
    }

    /**
     * Sends the job UpdateAgent to the servers of the stage. A server with an open job
     * UpdateAgent keeps that job. A server that seems to have the new agent already waits for
     * its report: JobOutcome saves the version of the result of a job before the new agent
     * starts, so only a report shows that the new agent runs.
     */
    private static function startStage(AgentRollout $r): void
    {
        $dispatcher = app(JobDispatcher::class);
        foreach ($r->servers as $i => $s) {
            if (self::handled($r) >= $r->stageTarget($r->stage)) {
                break;
            }
            if ($s['state'] !== 'pending') {
                continue;
            }
            $server = Server::find($s['id']);
            if ($reason = self::skipReason($server)) {
                self::set($r, $i, 'skipped', $reason);

                continue;
            }
            if (self::hasVersion($server, $r->to_version)) {
                self::set($r, $i, 'waiting');

                continue;
            }
            $open = AgentJob::where('server_id', $server->id)->where('action', AgentAction::UpdateAgent->value)
                ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->latest()->first();
            $openVersion = $open ? ltrim((string) ($open->payload['version'] ?? ''), 'v') : null;
            if ($openVersion !== null && version_compare($openVersion, $r->to_version, '<')) {
                // The agent refuses a second update while one runs.
                self::fail($r, $i, "The server has an update of its agent to version {$openVersion} that is not complete. Wait until it is complete, then select Resume.");

                continue;
            }
            $job = $open ?? $dispatcher->dispatch($server, AgentAction::UpdateAgent, ['version' => $r->to_version, 'allowDowngrade' => false],
                "Update agent on {$server->name} to {$r->to_version}", ref: $r->to_version);
            self::set($r, $i, 'updating', jobId: $job->id);
        }
        $r->save();
        // Each server of the stage was skipped, or failed: the next stage starts.
        if ($r->state === AgentRolloutState::Running && ! self::busy($r)) {
            self::advance($r);
        }
    }
}
