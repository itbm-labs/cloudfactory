<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\WebsiteStatus;
use App\Models\AgentJob;
use App\Models\Website;
use App\Models\WordPressSite;
use App\Plans\PlanFeatures;
use App\Services\WebsiteCopy;
use App\Services\WordPressPublish;
use Illuminate\Http\Request;

/**
 * The checks of the WordPress controllers (WordPressController and WordPressToolsController):
 * who can change WordPress on a website, and one WordPress job at a time.
 */
trait WordPressAccess
{
    use Concerns;

    /** The WordPress jobs that change a site. Only one of them runs on a website at a time. */
    private const BUSY_ACTIONS = [AgentAction::InstallWordPress, AgentAction::CheckWordPress, AgentAction::ConfigureWordPress, AgentAction::UpdateWordPress, AgentAction::RestoreWordPress, AgentAction::SetWordPressObjectCache, AgentAction::StageWordPress, AgentAction::PublishStagingCopy];

    /** A website that a user can change. */
    private function changeable(Request $request, string $websiteId): Website
    {
        $website = $this->findWebsite($request, $websiteId);
        WebsiteController::refuseFailed($website);
        PlanFeatures::requireFor($website, 'wordpress');
        abort_if($website->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension before you change WordPress.');

        return $website;
    }

    /** The WordPress site of a website that runs, when the site is ready. */
    private function ready(Website $website): WordPressSite
    {
        $site = $website->wordpress()->firstOrFail();
        abort_if($site->status !== WordPressSite::READY, 409, 'WordPress is not ready on this website. Check WordPress first.');
        abort_if($website->status !== WebsiteStatus::Running, 409, 'The website does not run. Start it first.');

        return $site;
    }

    /**
     * The open WordPress job of the website, if it has one. The publish of a staging copy is a
     * job of the live site that also reads the copy.
     */
    private function busyJob(Website $website): ?AgentJob
    {
        return AgentJob::where('website_id', $website->id)
            ->whereIn('action', array_map(fn (AgentAction $a) => $a->value, self::BUSY_ACTIONS))
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->latest()->first()
            ?? WordPressPublish::job($website);
    }

    /** One WordPress job at a time: an update and a roll back of the same site do not mix. */
    private function refuseBusy(Website $website): void
    {
        abort_if($this->busyJob($website) !== null, 409, 'WordPress has a job on this website now. Wait until it is complete.');
        $this->refuseCopying($website);
    }

    /**
     * The job that makes a staging copy or a clone reads the files and the database of the site.
     * So does the job that publishes a staging copy, which also changes its live site.
     */
    private function refuseCopying(Website $website): void
    {
        abort_if(WebsiteCopy::copyingFrom($website), 409, 'The panel makes a staging copy or a clone of this website now. Wait until it is complete.');
        abort_if(WordPressPublish::running($website), 409, 'The panel publishes a staging copy now. Wait until it is complete.');
    }
}
