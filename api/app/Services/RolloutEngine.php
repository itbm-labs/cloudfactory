<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\RolloutState;
use App\Enums\WebsiteStatus;
use App\Exceptions\StateChangeNotAllowed;
use App\Models\AgentJob;
use App\Models\Image;
use App\Models\Release;
use App\Models\Rollout;
use App\Models\Website;
use App\Services\Deploys\ImageBuilds;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * FR-1103 to FR-1107: update an image in stages (canary, 10%, 50%, then all websites).
 * A website that fails its health check goes back to the previous image. A stage starts
 * only when all websites of the previous stage are complete.
 */
class RolloutEngine
{
    /**
     * The key in the payload of a job whose failure gives the version that the container runs
     * (failed): the new version that the panel sends again after an update, a roll back, and
     * the jobs that were open during an update or a roll back (reverted).
     */
    public const FROM_CONTAINER = 'versionFromContainer';

    /** The jobs that write the container of a website with the image in their payload. */
    private const CONTAINER_ACTIONS = [
        AgentAction::ActivateRelease,
        AgentAction::CreateWebsite,
        AgentAction::Deploy,
        AgentAction::InstallDependencies,
        AgentAction::ReceiveWebsite,
        AgentAction::SetRuntime,
    ];

    public function __construct(private JobDispatcher $dispatcher) {}

    public function start(Image $image): Rollout
    {
        // Batch 1, finding 5: a stopped website gets the new image too. The agent writes its unit
        // and does not start it. A website that the panel could not make has no container to
        // update: it gets the new tag when the panel makes it again.
        // A website that runs an image that a deploy built from a Dockerfile does not run this
        // image. It gets the new tag when it runs its own image again (ImageBuilds).
        $ids = Website::where('image_id', $image->id)
            ->where('status', '!=', WebsiteStatus::Failed->value)
            ->whereNull('built_image')
            ->orderBy('created_at')
            ->pluck('id')
            ->all();

        // One transaction: the first stage can go to the end of the rollout at once, when each
        // website waits, and the end of the rollout locks rows.
        return DB::transaction(function () use ($image, $ids) {
            $rollout = Rollout::create([
                'image_id' => $image->id,
                'from_tag' => $image->tag,
                'to_tag' => $image->available_tag,
                'to_digest' => $image->available_digest,
                'state' => RolloutState::Running,
                'stage' => 0,
                'website_ids' => $ids,
                'updated_ids' => [],
                'rolled_back' => [],
            ]);
            $this->startStage($rollout);

            return $rollout;
        });
    }

    /**
     * Audit finding F06: each action of an administrator reads the rollout with a row lock and
     * checks its state (App\Enums\RolloutState). Thus a second click, a second try of the CLI or
     * a second administrator cannot do an action two times, and an action cannot run between
     * the steps of a job result (jobFinished).
     *
     * @param  callable(Rollout): void  $change
     *
     * @throws StateChangeNotAllowed
     */
    private function locked(Rollout $rollout, callable $change): void
    {
        DB::transaction(fn () => $change(Rollout::lockForUpdate()->findOrFail($rollout->id)));
        $rollout->refresh();
    }

    /** @throws StateChangeNotAllowed when the rollout does not run */
    public function pause(Rollout $rollout): void
    {
        $this->locked($rollout, fn (Rollout $locked) => $locked->changeTo(RolloutState::Paused));
    }

    /** @throws StateChangeNotAllowed when the rollout is not paused */
    public function resume(Rollout $rollout): void
    {
        $this->locked($rollout, function (Rollout $locked) {
            $locked->changeTo(RolloutState::Running);
            if (! $this->stageBusy($locked)) {
                $this->advance($locked);
            }
        });
    }

    /**
     * FR-1107: put all updated websites back on the previous image.
     *
     * @throws StateChangeNotAllowed when the rollout is complete or rolled back
     */
    public function rollBack(Rollout $rollout): void
    {
        $this->locked($rollout, function (Rollout $locked) {
            $locked->changeTo(RolloutState::RolledBack);

            // Jobs that the agent has not started do not run. The website stays on the version
            // that it has: the panel changes the website only when its job succeeds (updated). A
            // job that ended at this moment keeps its result: jobFinished then puts its website
            // back.
            AgentJob::where('rollout_id', $locked->id)
                ->where('state', JobState::Queued->value)
                ->whereNull('resent_at')
                ->lockForUpdate()
                ->get()
                ->each(function (AgentJob $job) {
                    $sendLock = Cache::lock("job-send:{$job->id}", 30);
                    if (! $sendLock->get()) {
                        return;
                    }
                    try {
                        $job->moveTo(JobState::Failed, ['error' => 'Stopped by the roll back.', 'finished_at' => now()]);
                    } finally {
                        $sendLock->release();
                    }
                });

            // A website that changed to a different image after its update keeps that image.
            foreach (Website::whereIn('id', $locked->updated_ids)->where('image_id', $locked->image_id)->get() as $website) {
                $this->revertWebsite($locked, $website);
            }
        });
    }

    private function revertWebsite(Rollout $rollout, Website $website): void
    {
        $title = "Roll back {$rollout->image->name} to {$rollout->from_tag}";
        // The image has the previous version until the end of the rollout. Thus the website
        // gets the previous tag with the digest of the image, and no pin.
        $previous = ['image_tag' => $rollout->from_tag, 'image_pin' => null];
        // The job would wait behind the deploy or the go back of the website, with the image and
        // the release of before that job. The panel sends it when that job is complete
        // (ImageBuilds).
        $more = [self::FROM_CONTAINER => true];
        if (ImageBuilds::lockOpenJob($website) !== null && ImageBuilds::sendAfterJob($website, $title, $rollout->from_tag, $more)) {
            $website->update($previous);
            $this->reverted($rollout, $website, null);

            return;
        }
        // That job can be complete now.
        $website->refresh();
        $website->update($previous);
        // The open jobs of the website run before the roll back. When such a job fails, the
        // website keeps the version of the roll back, not the version of the update.
        $this->reverted($rollout, $website, null);
        // A website that runs a built image gets the old tag when it runs its own image again.
        if ($website->built_image !== null) {
            return;
        }
        $this->dispatcher->dispatch($website->server, AgentAction::SetRuntime, JobDispatcher::websitePayload($website) + $more, $title, $website, $rollout->from_tag);
    }

    /**
     * Audit finding R2: two jobs of one stage can end at the same time. Each result reads the
     * rollout with a lock, so that no result is lost and the next stage starts one time only.
     */
    public function jobFinished(Rollout $rollout, AgentJob $job): void
    {
        DB::transaction(function () use ($rollout, $job) {
            $locked = Rollout::lockForUpdate()->find($rollout->id);
            if ($locked) {
                $this->recordResult($locked, $job);
            }
        });
    }

    private function recordResult(Rollout $rollout, AgentJob $job): void
    {
        // A job that was running during a roll back can still succeed. Put that website back too.
        if ($rollout->state === RolloutState::RolledBack) {
            if ($job->state === JobState::Succeeded && ($website = Website::find($job->website_id))) {
                if ($website->image_id === $rollout->image_id) {
                    $this->revertWebsite($rollout, $website);
                } else {
                    // The website changed to a different image during the update. When that
                    // change fails, the agent keeps the container of before it.
                    $this->reverted($rollout, $website, $job);
                }
            }

            return;
        }
        if ($job->state === JobState::Succeeded) {
            $rollout->updated_ids = array_values(array_unique([...$rollout->updated_ids, $job->website_id]));
            $this->updated($rollout, $job);
        } else {
            $rollout->rolled_back = [...$rollout->rolled_back, ['websiteId' => $job->website_id, 'reason' => $job->error ?? 'The health check failed.']];
        }
        $rollout->save();

        if ($rollout->state === RolloutState::Running && ! $this->stageBusy($rollout)) {
            $this->advance($rollout);
        }
    }

    /**
     * The update of a website succeeded. The website gets the new tag, and the digest of the job
     * in its pin: the image keeps the old digest until the end of the rollout. An empty digest
     * pulls the tag. The panel changes the website only now, so a job that it sends while the
     * update runs has the version of before the update, which is correct when the update fails.
     *
     * The agent runs such a job after the update, and the payload of a job does not change. So
     * the panel sends the new version again after that job. When a deploy or a go back is in
     * progress, the panel sends it when that job is complete, with the release of that job
     * (ImageBuilds::sendAfterJob). When such a job fails, it puts back the version of the update,
     * not the version of before the update (reverted). When the new version fails, the panel
     * finds the version that the container runs (failed).
     */
    private function updated(Rollout $rollout, AgentJob $job): void
    {
        $website = Website::with(['image', 'domains', 'server'])->find($job->website_id);
        if ($website === null) {
            return;
        }
        $version = ['digest' => (string) ($job->payload['website']['imageDigest'] ?? '')];
        // The deploy or the go back first, and then the website: the order of JobOutcome.
        $deploy = ImageBuilds::lockOpenJob($website);
        $website->refresh();
        $this->reverted($rollout, $website, $job);
        if ($website->image_id !== $rollout->image_id || $website->built_image !== null) {
            return;
        }
        $website->update(['image_tag' => $rollout->to_tag, 'image_pin' => $version]);

        $reference = $rollout->image->reference.':';
        $behind = AgentJob::where('website_id', $website->id)->whereKeyNot($job->id)->whereNull('finished_at')->get(['id', 'payload'])
            ->contains(fn (AgentJob $open) => str_starts_with((string) ($open->payload['website']['image'] ?? ''), $reference)
                && ($open->payload['website']['image'] !== $reference.$rollout->to_tag || (string) ($open->payload['website']['imageDigest'] ?? '') !== $version['digest']));
        if (! $behind) {
            return;
        }
        $title = "Update {$rollout->image->name} to {$rollout->to_tag}";
        $more = [self::FROM_CONTAINER => true];
        if ($deploy !== null && ImageBuilds::sendAfterJob($website, $title, $rollout->to_tag, $more)) {
            return;
        }
        $this->dispatcher->dispatch($website->server, AgentAction::SetRuntime, JobDispatcher::websitePayload($website) + $more, $title, $website, $rollout->to_tag);
    }

    /**
     * A job with FROM_CONTAINER failed, and the panel applied its own failure data. The agent
     * kept the container of before the job, and the agent runs the jobs of a website in the
     * order that the panel sent them. Thus the panel finds the version of the container from
     * the results of the jobs: the version of the last job that succeeded. When jobs are open,
     * the next job of the website runs after them, so the version of the last open job counts.
     * An update of a rollout counts only when it succeeds (updated), and a job of a built image
     * does not count. A job that waits for a deploy or a go back (thenRuntime) gets the version
     * that the website has then, so the website keeps the version of before the failure. So
     * does a website with no known version of its image. A job of a rollout with no failure data
     * of its own changes nothing when the website changed after the job: its later jobs have
     * that change. Only the images of administrators have such jobs: their pins have the
     * digest only.
     *
     * @param  array{image_id: string, image_tag: ?string, image_pin: ?array<string, mixed>}  $before
     */
    public static function failed(AgentJob $job, ?Website $website, array $before): void
    {
        if ($website === null) {
            return;
        }
        $website->refresh();
        // The pin of an image of a customer also holds its HTTP port and its start command
        // (ContainerImages::version). Such a website keeps the failure data of the job.
        if ($website->built_image !== null || $website->image->ofCustomer()) {
            return;
        }
        $p = $job->payload;
        if (! array_key_exists('revert', $p) && ! isset($p['previousTag'])) {
            $now = JobDispatcher::websitePayload($website)['website'];
            if ($now['image'] !== ($p['website']['image'] ?? null) || (string) $now['imageDigest'] !== (string) ($p['website']['imageDigest'] ?? '')) {
                return;
            }
        }
        // The jobs of the server of the website: a job of the old server of a move does not
        // change the container on the new server.
        $jobs = fn () => AgentJob::where('website_id', $website->id)->where('server_id', $website->server_id)->whereKeyNot($job->id)
            ->whereIn('action', self::CONTAINER_ACTIONS)->orderByDesc('created_at')->orderByDesc('id');
        $prefix = $website->image->reference.':';
        // A built image, or a different image, is not a version of the image.
        $ofImage = fn (AgentJob $other) => str_starts_with((string) ($other->payload['website']['image'] ?? ''), $prefix);
        $open = $jobs()->whereNull('finished_at')->whereNull('rollout_id')->get(['id', 'payload']);
        $last = $open->contains(fn (AgentJob $other) => isset($other->payload['thenRuntime'])) ? null
            : ($open->first($ofImage) ?? $jobs()->where('state', JobState::Succeeded->value)->limit(50)->get(['id', 'payload'])->first($ofImage));
        if ($last === null) {
            if ($website->image_id === $before['image_id']) {
                $website->update(['image_tag' => $before['image_tag'], 'image_pin' => $before['image_pin']]);
            }

            return;
        }
        $image = (string) $last->payload['website']['image'];
        $tag = substr($image, strlen($prefix));
        $digest = (string) ($last->payload['website']['imageDigest'] ?? '');
        // The version of the image itself needs no pin, as after a roll back.
        $same = $tag === $website->image->tag && $digest === (string) $website->image->digest;
        $website->update(['image_tag' => $tag, 'image_pin' => $same ? null : ['digest' => $digest]]);
    }

    /**
     * The open jobs of a website have the version of the time when the panel sent them in their
     * failure data ("revert", "previousTag"). After an update or a roll back, that version can
     * be wrong: when such a job fails, the agent keeps the container of before the job, and the
     * new version or the roll back runs after the job. So the failure of such a job gives the
     * version that the container runs (FROM_CONTAINER, failed). A job that does not put back
     * this image does not change.
     */
    private function reverted(Rollout $rollout, Website $website, ?AgentJob $job): void
    {
        foreach (AgentJob::where('website_id', $website->id)->when($job, fn ($q) => $q->whereKeyNot($job->id))->whereNull('finished_at')->get(['id', 'payload']) as $open) {
            $p = $open->payload;
            $revert = $p['revert'] ?? null;
            if (is_array($revert)) {
                $image = $revert['image_id'] ?? $p['revertIf']['image_id'] ?? $website->image_id;
                if ($image !== $rollout->image_id || ! (array_key_exists('image_tag', $revert) || array_key_exists('image_pin', $revert))) {
                    continue;
                }
            } elseif (! isset($p['previousTag']) || ($p['previousImageId'] ?? $website->image_id) !== $rollout->image_id) {
                continue;
            }
            $p[self::FROM_CONTAINER] = true;
            $open->update(['payload' => $p]);
        }
    }

    private function stageBusy(Rollout $rollout): bool
    {
        return AgentJob::where('rollout_id', $rollout->id)
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])
            ->exists();
    }

    private function advance(Rollout $rollout): void
    {
        // A canary that fails stops the rollout. An administrator then decides.
        if ($rollout->stage === 0 && count($rollout->rolled_back) > 0) {
            $rollout->update(['state' => RolloutState::Paused]);

            return;
        }
        if ($rollout->stage >= count(Rollout::STAGES) - 1) {
            $rollout->update(['state' => RolloutState::Done]);
            // The digest only: the HTTP port and the start command of an image of an
            // administrator apply to all its websites when the administrator changes them.
            $before = ['digest' => (string) $rollout->image->digest];
            // A new tag with no known digest does not keep the digest of the old tag.
            $digest = $rollout->to_digest ?? $rollout->image->available_digest ?? ($rollout->to_tag === $rollout->image->tag ? $rollout->image->digest : null);
            $after = ['digest' => (string) $digest];
            $clearAvailable = $rollout->image->available_tag === $rollout->to_tag
                && ($rollout->to_digest === null || $rollout->image->available_digest === $rollout->to_digest);
            $rollout->image->update([
                'tag' => $rollout->to_tag,
                'digest' => $digest,
                ...($clearAvailable ? ['available_tag' => null, 'available_digest' => null] : []),
            ]);
            // The updated websites that still run the new version follow the image now. An
            // updated website can run the old version again, for example after a change of its
            // image and a revert, or a go back. Then it has no tag and no pin of the update.
            $current = Website::whereIn('id', $rollout->updated_ids)->where('image_id', $rollout->image_id)->where('image_tag', $rollout->to_tag)->get()
                ->filter(fn (Website $w) => $w->image_pin == $after)->modelKeys();
            Website::whereIn('id', $current)->update(['image_tag' => null, 'image_pin' => null]);
            // A website that does not run the new version keeps the old tag and the old digest
            // (image_pin), so that the panel shows what its container runs, and its next job
            // does not run the new version with no health check. This includes a website whose
            // update failed: it has the old tag already. A website with a pin from an earlier
            // version keeps that pin. A website that the panel could not make has no container,
            // so it follows the image. A website that runs a built image follows the image too,
            // unless its deploy or go back that is in progress runs its own image. The open job
            // is locked first, and then the website is read again: the job cannot end between
            // the two reads (JobOutcome locks the job, and then changes the website).
            $old = Website::where('image_id', $rollout->image_id)->whereNotIn('id', $current)
                ->where(fn ($q) => $q->whereNull('image_tag')->orWhere('image_tag', $rollout->from_tag))
                ->where('status', '!=', WebsiteStatus::Failed->value)
                ->get()
                ->filter(function (Website $w) {
                    $own = ImageBuilds::runsOwnImage($w, lock: true);
                    $w->refresh();

                    return $w->built_image === null || $own;
                });
            Website::whereIn('id', $old->modelKeys())->update(['image_tag' => $rollout->from_tag]);
            $old->whereNull('image_pin')->each(fn (Website $w) => $w->update(['image_pin' => $before]));

            return;
        }
        $rollout->update(['stage' => $rollout->stage + 1]);
        $this->startStage($rollout);
    }

    private function startStage(Rollout $rollout): void
    {
        // Batch 1, finding 5: websites made during the rollout are part of the later stages.
        $new = Website::where('image_id', $rollout->image_id)->whereNotIn('id', $rollout->website_ids)
            ->where('status', '!=', WebsiteStatus::Failed->value)->whereNull('built_image')
            ->where(fn ($q) => $q->whereNull('image_tag')->orWhere('image_tag', $rollout->from_tag))
            ->orderBy('created_at')->pluck('id')->all();
        if ($new) {
            $rollout->update(['website_ids' => [...$rollout->website_ids, ...$new]]);
        }
        $done = count($rollout->updated_ids) + count($rollout->rolled_back);
        $target = $rollout->stageTarget($rollout->stage);
        $handled = [...$rollout->updated_ids, ...array_column($rollout->rolled_back, 'websiteId')];
        // A website that moves to a different server gets the new image in a later stage. At
        // the end of the rollout, a website that still moves keeps the old tag. A website that
        // runs a built image, or whose deploy or go back is in progress, is the same: the job of
        // the update would put back the image and the release of before that job (Deploys::busy).
        $waiting = Website::whereIn('id', $rollout->website_ids)
            ->where(fn ($q) => $q->where('status', WebsiteStatus::Moving->value)->orWhereNotNull('built_image')
                ->orWhereHas('releases', fn ($r) => $r->where('state', Release::BUILDING))
                ->orWhereIn('id', AgentJob::select('website_id')->where('action', AgentAction::ActivateRelease->value)->whereNull('finished_at')))
            ->pluck('id')->all();
        // A website that changed to a different image, that the panel could not make, or that
        // was removed does not get the update.
        $gone = array_diff($rollout->website_ids, Website::whereIn('id', $rollout->website_ids)->where('image_id', $rollout->image_id)
            ->where('status', '!=', WebsiteStatus::Failed->value)->pluck('id')->all());
        $next = array_slice(array_values(array_diff($rollout->website_ids, $handled, $waiting, $gone)), 0, max(0, $target - $done));

        if ($next === []) {
            $this->advance($rollout);

            return;
        }

        $image = $rollout->image;
        foreach (Website::whereIn('id', $next)->get() as $website) {
            // The website keeps its tag and its pin until the job succeeds (updated). Thus a job
            // that fails, or that the roll back stops, changes nothing in the panel (an empty
            // "revert").
            $payload = JobDispatcher::websitePayload($website);
            $payload['website']['image'] = $image->reference.':'.$rollout->to_tag;
            $payload['website']['imageDigest'] = $rollout->to_digest ?? $image->available_digest;
            $payload['previousImageId'] = $image->id;
            $payload['previousTag'] = $website->currentTag();
            $payload['revert'] = [];
            $payload['healthCheck'] = JobDispatcher::HEALTH_CHECK;
            $this->dispatcher->dispatch($website->server, AgentAction::SetRuntime, $payload, "Update {$image->name} to {$rollout->to_tag}", $website, $rollout->to_tag, $rollout->id);
        }
    }
}
