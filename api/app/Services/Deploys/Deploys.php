<?php

namespace App\Services\Deploys;

use App\Enums\AgentAction;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Api\DeployController;
use App\Models\AgentJob;
use App\Models\GitSource;
use App\Models\Release;
use App\Models\Website;
use App\Plans\PlanFeatures;
use App\Services\Audit;
use App\Services\JobDispatcher;
use Illuminate\Http\Request;

/** The rules of the deploys that the panel starts by itself: from a webhook, a check or a queue. */
final class Deploys
{
    /** True when a deploy or a change of the release of the website is in progress. */
    public static function busy(Website $website): bool
    {
        return $website->releases()->where('state', Release::BUILDING)->exists()
            || AgentJob::where('website_id', $website->id)->where('action', AgentAction::ActivateRelease)->whereNull('finished_at')->exists();
    }

    /**
     * True when the website can deploy now: it operates, it does not move to a different
     * server, its customer is not suspended, and its plan includes Git deploys. A website that
     * moves deploys when the move is complete. A website that builds its image from a Dockerfile
     * must run a container image, and its plan must include own container images (ImageBuilds).
     */
    public static function allowed(?Website $website): bool
    {
        return $website !== null
            && ! in_array($website->status, [WebsiteStatus::Failed, WebsiteStatus::Moving], true)
            && ! ($website->customer?->isSuspended() ?? false)
            && PlanFeatures::allows($website, 'git_deploys')
            && (! $website->gitSource?->buildsImage() || ImageBuilds::allowed($website));
    }

    /**
     * A push from the Git host: the webhook of a website, or the webhook of the GitHub App for
     * a source with a GitHub account. A push to the branch of the source starts a deploy when
     * the trigger is "webhook". A push during a deploy starts a deploy when that deploy is
     * complete (jobFinished).
     *
     * @return array{0: int, 1: array{status: string, message: string, releaseId?: string}} the HTTP status and the answer
     */
    public static function push(GitSource $source, WebhookEvent $event, Request $request, JobDispatcher $jobs): array
    {
        if ($source->trigger !== GitSource::WEBHOOK) {
            return [200, ['status' => 'ignored', 'message' => 'The deploys of this website do not start with the webhook.']];
        }
        if (! $event->pushed($source->branch)) {
            return [200, ['status' => 'ignored', 'message' => "The deploys of this website use the branch {$source->branch}."]];
        }
        $website = $source->website()->with(['image', 'domains', 'server', 'customer'])->firstOrFail();
        if (! self::allowed($website)) {
            return [409, ['status' => 'refused', 'message' => 'The website cannot deploy now.']];
        }
        $commit = $event->commit($source->branch);
        if (self::busy($website)) {
            $source->update(['deploy_queued' => true, 'queued_commit' => $commit]);

            return [202, ['status' => 'queued', 'message' => 'A deploy is in progress. The panel deploys this push when it is complete.']];
        }
        [$release] = DeployController::deploy($jobs, $website, $source, GitSource::WEBHOOK, commit: $commit);
        Audit::record($request, 'Started deploy from webhook', $website->name, $website->customer_id);

        return [202, ['status' => 'started', 'message' => 'The deploy started.', 'releaseId' => $release->id]];
    }

    /** The ID of the commit of the last release that has one, or null. */
    public static function lastCommit(Website $website): ?string
    {
        return $website->releases()->whereNotNull('commit')->value('commit');
    }

    /**
     * A deploy or a change of the release is complete. A change of the runtime that waited for
     * it goes to the server (ImageBuilds). When a push came during it, the panel deploys the
     * branch now, unless the deploy that is complete got the commit of the push.
     */
    public static function jobFinished(AgentJob $job, JobDispatcher $jobs): ?Release
    {
        if (! $job->website_id || ! in_array($job->action, [AgentAction::Deploy, AgentAction::ActivateRelease], true)) {
            return null;
        }
        ImageBuilds::jobFinished($job, $jobs);
        $source = GitSource::where('website_id', $job->website_id)->where('deploy_queued', true)->first();
        if (! $source) {
            return null;
        }
        $commit = $source->queued_commit;
        $source->update(['deploy_queued' => false, 'queued_commit' => null]);
        $website = $source->website()->with(['image', 'domains', 'server', 'customer'])->first();
        if ($source->trigger !== GitSource::WEBHOOK || ! self::allowed($website) || self::busy($website)) {
            return null;
        }
        if ($commit !== null && $job->action === AgentAction::Deploy && self::lastCommit($website) === $commit) {
            return null;
        }
        [$release] = DeployController::deploy($jobs, $website, $source, GitSource::WEBHOOK, commit: $commit);
        Audit::system('Started deploy from webhook', $website->name, $website->customer_id);

        return $release;
    }
}
