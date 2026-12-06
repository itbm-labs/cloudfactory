<?php

namespace App\Jobs;

use App\Models\AgentJob;
use App\Models\GitSource;
use App\Models\Preview;
use App\Models\Release;
use App\Models\Website;
use App\Services\Git\GitHubApp;
use App\Services\Git\GitHubException;
use App\Services\Git\GitHubFeedback;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends the state of a deploy to GitHub (docs/github-app.md#feedback-on-github): a commit status,
 * and a GitHub deployment with its statuses. The job has only IDs: the queue payload has no
 * token and no secret. The token of the commit status can only write the commit statuses of the
 * one repository, and the token of the deployment can only write its deployments.
 */
final class ReportCommitStatus implements ShouldQueue
{
    use Queueable;

    /** The deploy is in the queue. */
    public const QUEUED = 'queued';

    /** The agent accepted the deploy. */
    public const STARTED = 'started';

    /** The deploy is complete. */
    public const FINISHED = 'finished';

    public int $tries = 5;

    public int $timeout = 60;

    /** @param 'queued'|'started'|'finished' $event */
    public function __construct(public string $releaseId, public string $event) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 120, 600];
    }

    public function handle(GitHubApp $github): void
    {
        // Two jobs of one deploy do not make two GitHub deployments.
        Cache::lock('github:release-feedback:'.$this->releaseId, 30)->block(10, fn () => $this->report($github));
    }

    private function report(GitHubApp $github): void
    {
        $release = Release::find($this->releaseId);
        $website = $release ? Website::with('projectEnvironment')->find($release->website_id) : null;
        $source = $website ? GitSource::where('website_id', $website->id)->first() : null;
        if (! $release || ! $source?->usesGitHubApp() || ! $source->githubInstallation?->isActive()) {
            return;
        }
        $source->setRelation('website', $website);
        $final = $this->event === self::FINISHED;
        // A late job does not put "pending" on a deploy that is complete.
        if ($final === ($release->state === Release::BUILDING)) {
            return;
        }
        // A late "queued" job does not go back from the state "started".
        $event = $this->event === self::QUEUED && $release->agent_job_id && AgentJob::whereKey($release->agent_job_id)->whereNotNull('started_at')->exists()
            ? self::STARTED : $this->event;
        $preview = Preview::where('preview_website_id', $website->id)->first();
        $url = GitHubApp::panelUrl().'/websites/'.$website->id.'/deploys';
        try {
            // The commit of a deploy by hand: the head of the branch when the deploy starts.
            $commit = $final ? $release->commit : ($release->commit ?? $release->github_status_commit ?? $github->branchHead($source, $release->ref));
        } catch (GitHubException $e) {
            // A temporary error: the queue tries again.
            if ($e->temporary) {
                throw $e;
            }
            Log::info('The panel did not send a commit status to GitHub.', ['release' => $release->id, 'reason' => $e->reason]);

            return;
        }
        if (! $final && $commit !== null && $release->github_status_commit !== $commit) {
            $release->update(['github_status_commit' => $commit]);
        }
        [$state, $text] = $final ? self::result($release, $website) : ['pending', $event === self::QUEUED
            ? "The deploy to {$website->name} is in the queue." : "Cloudfactory deploys this commit to {$website->name}."];
        // Each call is separate: an error of the commit status does not stop the deployment.
        $errors = [];
        try {
            $this->sendStatuses($github, $release, $source, $final ? null : $commit, $state, $text, $url, $preview ? GitHubApp::PREVIEW_CONTEXT : GitHubApp::CONTEXT);
        } catch (GitHubException $e) {
            $errors['The panel did not send a commit status to GitHub.'] = $e;
        }
        try {
            $this->sendDeployment($github, $release, $website, $source, $preview, $event, $commit ?? $release->github_status_commit, $state, $text, $url);
        } catch (GitHubException $e) {
            $errors['The panel did not send a deployment status to GitHub.'] = $e;
        }
        $temporary = null;
        foreach ($errors as $message => $e) {
            if ($e->temporary) {
                $temporary ??= $e;
            } else {
                Log::info($message, ['release' => $release->id, 'reason' => $e->reason]);
            }
        }
        // A temporary error: the queue tries again.
        if ($temporary !== null) {
            throw $temporary;
        }
    }

    /**
     * The commit status "pending" on the commit of the deploy, or the final state on the
     * commit that the agent deployed and on the commit that got "pending".
     *
     * @throws GitHubException
     */
    private function sendStatuses(GitHubApp $github, Release $release, GitSource $source, ?string $pending, string $state, string $text, string $url, string $context): void
    {
        if ($pending !== null) {
            $github->setCommitStatus($source, $pending, $state, Str::limit($text, 140), $url, $context);

            return;
        }
        if ($this->event !== self::FINISHED) {
            return;
        }
        foreach (array_values(array_unique(array_filter([$release->commit, $release->github_status_commit]))) as $commit) {
            $description = $commit === $release->commit ? $text : 'The deploy of the newer commit '.substr((string) $release->commit, 0, 7).' contains this commit.';
            $github->setCommitStatus($source, $commit, $state, Str::limit($description, 140), $url, $context);
        }
    }

    /**
     * The GitHub deployment of the deploy: the panel makes it once, on the commit of the deploy,
     * and then sets its state: "queued", "in_progress", and "success" or "failure". The deployment
     * of a preview that the panel removes becomes inactive.
     *
     * @throws GitHubException
     */
    private function sendDeployment(GitHubApp $github, Release $release, Website $website, GitSource $source, ?Preview $preview, string $event, ?string $commit, string $state, string $text, string $url): void
    {
        $id = $release->github_deployment_id;
        // For example, the pull request closed while the deploy ran. The agent removes the
        // preview website after the deploy, so GitHub must not show the preview as live again.
        if ($preview && GitHubFeedback::removing($preview)) {
            if ($id !== null) {
                $github->setDeploymentStatus($source, $id, 'inactive', 'The panel removed the preview website.', null, null);
            }

            return;
        }
        if ($id === null) {
            if ($commit === null) {
                return;
            }
            // A preview has its own environment, which GitHub shows as inactive after the removal.
            $environment = $preview ? 'preview/pr-'.$preview->number : $website->name;
            $production = ! $preview && in_array($website->projectEnvironment?->name, [null, 'production'], true);
            $id = $github->createDeployment($source, $commit, $environment, Str::limit($text, 140), $production, $preview !== null);
            $release->update(['github_deployment_id' => $id]);
        }
        $final = $event === self::FINISHED;
        $github->setDeploymentStatus($source, $id, match ($event) {
            self::QUEUED => 'queued',
            self::STARTED => 'in_progress',
            default => $state,
        }, Str::limit($text, 140), $final ? 'https://'.$website->name : null, $url);
    }

    /**
     * The state and the description of a deploy that is complete.
     *
     * @return array{string, string}
     */
    public static function result(Release $release, Website $website): array
    {
        return match (true) {
            $release->state === Release::READY && $release->health_error === null => ['success', "{$website->name} serves this commit."],
            $release->state === Release::READY => ['failure', "The health check failed after the migration. {$website->name} kept this release."],
            default => ['failure', "The deploy to {$website->name} failed. Open the deploys in the panel for the cause."],
        };
    }

    public function failed(Throwable $e): void
    {
        Log::warning('The panel did not send the state of a deploy to GitHub.', ['release' => $this->releaseId, 'reason' => $e instanceof GitHubException ? $e->reason : 'error']);
    }
}
