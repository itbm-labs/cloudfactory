<?php

namespace App\Services\Git;

use App\Enums\AgentAction;
use App\Jobs\ReportCommitStatus;
use App\Jobs\ReportPreviewComment;
use App\Models\AgentJob;
use App\Models\GitHubApp as GitHubAppRecord;
use App\Models\GitHubInstallation;
use App\Models\GitSource;
use App\Models\Preview;
use App\Models\Release;
use App\Providers\DemoServiceProvider;

/**
 * The feedback of the deploys and the previews on GitHub (docs/github-app.md#feedback-on-github):
 * a commit status and a GitHub deployment for each deploy, and one comment on each pull request
 * with a preview. The methods only dispatch queued jobs after the transaction. They never call
 * GitHub, and they do nothing for a source with no GitHub account, in the demonstration mode, or
 * with no app.
 */
final class GitHubFeedback
{
    /** A deploy is in the queue (DeployController::deploy). */
    public static function queued(Release $release, GitSource $source): void
    {
        if (! self::reports($source)) {
            return;
        }
        ReportCommitStatus::dispatch($release->id, ReportCommitStatus::QUEUED)->afterCommit();
        $preview = Preview::where('preview_website_id', $release->website_id)->first();
        if ($preview) {
            ReportPreviewComment::dispatch($preview->id, ReportPreviewComment::DEPLOYING)->afterCommit();
        }
    }

    /** The agent accepted a job (JobOutcome::started). */
    public static function started(AgentJob $job): void
    {
        if ($job->action !== AgentAction::Deploy || ! $job->website_id || ! is_string($job->payload['releaseId'] ?? null)) {
            return;
        }
        if (self::reports(GitSource::where('website_id', $job->website_id)->first())) {
            ReportCommitStatus::dispatch($job->payload['releaseId'], ReportCommitStatus::STARTED)->afterCommit();
        }
    }

    /** A job is complete (JobOutcome::finish, in its transaction). */
    public static function jobFinished(AgentJob $job, bool $succeeded): void
    {
        if (! $job->website_id || ! in_array($job->action, [AgentAction::Deploy, AgentAction::CreateWebsite], true)) {
            return;
        }
        $preview = Preview::where('preview_website_id', $job->website_id)->first();
        if ($job->action === AgentAction::CreateWebsite) {
            // The panel could not make the preview website.
            if ($preview && ! $succeeded && self::reports(GitSource::where('website_id', $preview->website_id)->first())) {
                ReportPreviewComment::dispatch($preview->id, ReportPreviewComment::FAILED)->afterCommit();
            }

            return;
        }
        if (! is_string($job->payload['releaseId'] ?? null) || ! self::reports(GitSource::where('website_id', $job->website_id)->first())) {
            return;
        }
        ReportCommitStatus::dispatch($job->payload['releaseId'], ReportCommitStatus::FINISHED)->afterCommit();
        if ($preview) {
            ReportPreviewComment::dispatch($preview->id, $succeeded ? ReportPreviewComment::LIVE : ReportPreviewComment::FAILED)->afterCommit();
        }
    }

    /** The panel makes a preview website (Previews::make). */
    public static function previewMade(Preview $preview): void
    {
        if (self::reports(GitSource::where('website_id', $preview->website_id)->first())) {
            ReportPreviewComment::dispatch($preview->id, ReportPreviewComment::MAKING)->afterCommit();
        }
    }

    /**
     * The panel removes a preview (Previews::remove). The job gets the values of the preview,
     * because the row goes with the preview website: the comment, and the last GitHub deployment
     * of the preview, which becomes inactive.
     */
    public static function previewRemoved(Preview $preview): void
    {
        $deployment = $preview->preview_website_id ? Release::where('website_id', $preview->preview_website_id)->whereNotNull('github_deployment_id')
            ->reorder()->orderByDesc('created_at')->orderByDesc('id')->value('github_deployment_id') : null;
        if ((! $preview->github_comment_id && ! $deployment) || ! self::reports(GitSource::where('website_id', $preview->website_id)->first())) {
            return;
        }
        ReportPreviewComment::dispatch($preview->id, ReportPreviewComment::REMOVED, [
            'websiteId' => $preview->website_id,
            'number' => $preview->number,
            'commentId' => $preview->github_comment_id,
            'name' => $preview->previewWebsite?->name,
            'deploymentId' => $deployment !== null ? (int) $deployment : null,
        ])->afterCommit();
    }

    /**
     * True while the panel removes the website of a preview: a job DeleteWebsite of it is open.
     * The agent runs that job after a deploy that runs, so a late job of the deploy must not
     * show the preview as live again.
     */
    public static function removing(Preview $preview): bool
    {
        return $preview->preview_website_id !== null && AgentJob::where('website_id', $preview->preview_website_id)
            ->where('action', AgentAction::DeleteWebsite)->whereNull('finished_at')->exists();
    }

    /**
     * The comment of the panel on a pull request. Each value comes from the panel: the comment
     * has no title, no branch name and no other text of the pull request.
     */
    public static function commentBody(string $state, ?string $name, ?string $commit, string $panelUrl): string
    {
        $rows = [
            ['Address', $state === ReportPreviewComment::REMOVED ? 'The panel removed the preview website.' : ($name ? 'https://'.$name : 'The panel makes the preview website.')],
            ['State', match ($state) {
                ReportPreviewComment::MAKING => 'The panel makes the preview website.',
                ReportPreviewComment::DEPLOYING => 'Deploying',
                ReportPreviewComment::LIVE => 'Live',
                ReportPreviewComment::FAILED => 'The deploy failed. Open the deploys in the panel for the cause.',
                default => 'Removed. The pull request closed, or a user removed the preview.',
            }],
        ];
        if ($state !== ReportPreviewComment::REMOVED) {
            if ($commit !== null && preg_match('/^[0-9a-f]{7,64}$/', $commit)) {
                $rows[] = ['Commit', '`'.substr($commit, 0, 7).'`'];
            }
            $rows[] = ['Panel', '[Deploys of the preview]('.$panelUrl.')'];
        }
        $table = implode("\n", array_map(fn (array $row) => "| {$row[0]} | {$row[1]} |", $rows));

        return ReportPreviewComment::MARKER."\n### Preview of this pull request\n\n| | |\n| --- | --- |\n{$table}\n\nCloudfactory changes this comment after each deploy.\n";
    }

    /** True when the panel sends feedback for the Git source. */
    private static function reports(?GitSource $source): bool
    {
        if (! $source?->usesGitHubApp() || DemoServiceProvider::enabled()) {
            return false;
        }
        $installation = GitHubInstallation::find($source->github_installation_id);

        return $installation?->isActive() && GitHubAppRecord::current()?->id === $installation->github_app_id;
    }
}
