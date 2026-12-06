<?php

namespace App\Jobs;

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
use Throwable;

/**
 * Writes the comment of the panel on a pull request with a preview: the address and the state
 * of the preview (docs/github-app.md#feedback-on-github). The panel makes one comment for each
 * pull request, and changes it after each deploy. When the preview goes, the last GitHub
 * deployment of the preview becomes inactive. The job has only IDs and values of the panel: the
 * queue payload has no token.
 */
final class ReportPreviewComment implements ShouldQueue
{
    use Queueable;

    public const MAKING = 'making';

    public const DEPLOYING = 'deploying';

    public const LIVE = 'live';

    public const FAILED = 'failed';

    public const REMOVED = 'removed';

    /** The first line of the comment. */
    public const MARKER = '<!-- cloudfactory:preview -->';

    public int $tries = 5;

    public int $timeout = 60;

    /** @param array{websiteId?: string, number?: int, commentId?: int|null, name?: string|null, deploymentId?: int|null} $removed the values of a preview that the panel removes */
    public function __construct(public string $previewId, public string $state, public array $removed = []) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 120, 600];
    }

    public function handle(GitHubApp $github): void
    {
        // Two jobs of one preview do not make two comments.
        Cache::lock('github:preview-comment:'.$this->previewId, 30)->block(10, fn () => $this->write($github));
    }

    private function write(GitHubApp $github): void
    {
        $preview = Preview::with('previewWebsite')->find($this->previewId);
        $state = $this->state;
        $deploymentId = null;
        if ($state === self::REMOVED) {
            $websiteId = (string) ($this->removed['websiteId'] ?? '');
            $number = (int) ($this->removed['number'] ?? 0);
            $commentId = $preview?->github_comment_id ?? (isset($this->removed['commentId']) ? (int) $this->removed['commentId'] : null);
            $name = $this->removed['name'] ?? null;
            $deploymentId = isset($this->removed['deploymentId']) ? (int) $this->removed['deploymentId'] : null;
        } elseif ($preview) {
            $websiteId = $preview->website_id;
            $number = $preview->number;
            $commentId = $preview->github_comment_id;
            $name = $preview->previewWebsite?->name;
            // For example, the pull request closed while a deploy ran: the comment stays "Removed".
            if (GitHubFeedback::removing($preview)) {
                $state = self::REMOVED;
            }
        } else {
            return;
        }
        $removed = $state === self::REMOVED;
        // The panel makes no comment only to say "removed".
        if ($removed && ! $commentId && ! $deploymentId) {
            return;
        }
        $website = Website::find($websiteId);
        $source = $website ? GitSource::where('website_id', $website->id)->first() : null;
        if (! $source?->usesGitHubApp() || ! $source->githubInstallation?->isActive() || $number < 1) {
            return;
        }
        $source->setRelation('website', $website);
        // Each call is separate: an error of the comment does not stop the deployment status.
        $errors = [];
        if (! $removed || $commentId) {
            try {
                $this->comment($github, $source, $preview, $state, $websiteId, $number, $commentId, is_string($name) ? $name : null);
            } catch (GitHubException $e) {
                $errors['The panel did not write the preview comment on GitHub.'] = $e;
            }
        }
        // GitHub shows the environment of the removed preview as inactive.
        if ($deploymentId) {
            try {
                $github->setDeploymentStatus($source, $deploymentId, 'inactive', 'The panel removed the preview website.', null, null);
            } catch (GitHubException $e) {
                $errors['The panel did not send a deployment status to GitHub.'] = $e;
            }
        }
        $temporary = null;
        foreach ($errors as $message => $e) {
            if ($e->temporary) {
                $temporary ??= $e;
            } else {
                Log::info($message, ['preview' => $this->previewId, 'reason' => $e->reason]);
            }
        }
        // A temporary error: the queue tries again.
        if ($temporary !== null) {
            throw $temporary;
        }
    }

    /**
     * Writes the comment, and keeps its ID.
     *
     * @throws GitHubException
     */
    private function comment(GitHubApp $github, GitSource $source, ?Preview $preview, string $state, string $websiteId, int $number, ?int $commentId, ?string $name): void
    {
        [$state, $commit] = self::current($preview, $state);
        $site = $preview?->previewWebsite;
        $body = GitHubFeedback::commentBody($state, $name, $commit, GitHubApp::panelUrl().'/websites/'.($site?->id ?? $websiteId).'/deploys');
        $id = $github->writeComment($source, $number, $commentId, $body);
        if ($preview && $preview->github_comment_id !== $id) {
            $preview->update(['github_comment_id' => $id]);
        }
    }

    /**
     * The state of the comment and the commit of the last deploy. The last release of the
     * preview website gives the state when the job runs, so that a late job does not show an
     * old state.
     *
     * @return array{string, string|null}
     */
    private static function current(?Preview $preview, string $state): array
    {
        $release = $preview?->previewWebsite?->releases()->reorder()->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($state === self::REMOVED || $state === self::MAKING || ! $release) {
            return [$state, $release?->commit];
        }

        return [match ($release->state) {
            Release::BUILDING => self::DEPLOYING,
            Release::FAILED => self::FAILED,
            default => self::LIVE,
        }, $release->commit ?? $release->github_status_commit];
    }

    public function failed(Throwable $e): void
    {
        Log::warning('The panel did not write the preview comment on GitHub.', ['preview' => $this->previewId, 'reason' => $e instanceof GitHubException ? $e->reason : 'error']);
    }
}
