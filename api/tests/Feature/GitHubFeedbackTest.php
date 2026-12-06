<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Jobs\ReportCommitStatus;
use App\Jobs\ReportPreviewComment;
use App\Models\AgentJob;
use App\Models\GitHubApp as GitHubAppRecord;
use App\Models\GitHubInstallation;
use App\Models\GitSource;
use App\Models\Preview;
use App\Models\Project;
use App\Models\Release;
use App\Models\Website;
use App\Services\Git\GitHubApp;
use App\Services\Git\GitHubException;
use App\Services\JobOutcome;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GitHub;
use Tests\TestCase;

/**
 * The feedback on GitHub (GitHubFeedback, ReportCommitStatus, ReportPreviewComment): a commit
 * status for each deploy, and one comment on each pull request with a preview. The queue is
 * fake in the tests, so each test runs the jobs that the panel dispatched.
 */
class GitHubFeedbackTest extends TestCase
{
    use GitHub;

    private const PUSHED = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private GitHubAppRecord $githubApp;

    private Website $site;

    private GitHubInstallation $installation;

    private GitSource $source;

    /** @var array<class-string, int> the number of dispatched jobs of each class that the test ran */
    private array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloudfactory.panel_domain' => 'panel.example.com']);
        $this->githubApp = $this->githubApp();
        $this->site = $this->website($this->customer(), $this->server(), $this->image());
        $this->installation = $this->githubInstallation($this->githubApp, $this->site->customer);
        $this->source = $this->githubSource($this->site, $this->installation, ['trigger' => GitSource::WEBHOOK]);
    }

    /** Runs the jobs of the class that the panel dispatched since the last call. */
    private function runQueued(string $class): int
    {
        $jobs = Queue::pushed($class)->values()->slice($this->ran[$class] ?? 0)->values();
        $this->ran[$class] = ($this->ran[$class] ?? 0) + $jobs->count();
        foreach ($jobs as $job) {
            $job->handle(app(GitHubApp::class));
        }

        return $jobs->count();
    }

    /** The requests that set a commit status. */
    private function statuses(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/statuses/'))->map(fn ($pair) => $pair[0])->values()->all();
    }

    /** Removes the fakes and the recorded requests of the HTTP client, and fakes GitHub again. */
    private function resetGitHub(array $more): void
    {
        $this->app->forgetInstance('Illuminate\Http\Client\Factory');
        Http::clearResolvedInstances();
        $this->fakeGitHub($more);
    }

    /** The requests that make a GitHub deployment. */
    private function deployments(): array
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/deployments'))->map(fn ($pair) => $pair[0])->values()->all();
    }

    /** The requests that set the state of a GitHub deployment. */
    private function deploymentStatuses(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/deployments/'))->map(fn ($pair) => $pair[0])->values()->all();
    }

    /** The requests that write a comment. */
    private function comments(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/issues/'))->map(fn ($pair) => $pair[0])->values()->all();
    }

    private function deployJob(?Website $website = null): AgentJob
    {
        return AgentJob::where(['website_id' => ($website ?? $this->site)->id, 'action' => AgentAction::Deploy])->latest('created_at')->orderByDesc('id')->firstOrFail();
    }

    /** A push of the app to main starts a deploy of the commit. */
    private function pushDeploy(string $commit = self::PUSHED): Release
    {
        $id = $this->appHook('push', self::pushEvent('main', $commit))->assertAccepted()->json('websites.0.releaseId');

        return Release::findOrFail($id);
    }

    private function finish(AgentJob $job, JobState $state, array $result = [], ?string $error = null): void
    {
        app(JobOutcome::class)->started($job);
        app(JobOutcome::class)->finish($job, $state, $error, $result);
    }

    /** Turns on the previews, and opens pull request 12 with the title. Gives the preview. */
    private function openPullRequest(string $title = 'Add the CSV export'): Preview
    {
        $this->source->update(['previews' => true, 'preview_domain' => 'preview.acme.example', 'preview_limit' => 3]);
        $this->appHook('pull_request', $this->pullRequest('opened', $title))->assertAccepted();

        return Preview::sole();
    }

    private function pullRequest(string $action, string $title = 'Add the CSV export'): array
    {
        return [
            'action' => $action, 'number' => 12,
            'pull_request' => [
                'number' => 12, 'title' => $title, 'html_url' => 'https://github.com/acme-example/api/pull/12',
                'head' => ['ref' => 'feature/invoice-csv', 'sha' => str_repeat('e', 40), 'repo' => ['full_name' => 'acme-example/api']],
                'base' => ['ref' => 'main', 'repo' => ['full_name' => 'acme-example/api']],
            ],
            'repository' => ['id' => self::REPOSITORY_ID, 'full_name' => 'acme-example/api'],
            'installation' => ['id' => self::INSTALLATION],
        ];
    }

    public function test_a_queued_deploy_sends_pending(): void
    {
        $this->fakeGitHub();
        $release = $this->pushDeploy();
        Http::assertNothingSent();
        Queue::assertPushed(ReportCommitStatus::class, fn (ReportCommitStatus $job) => $job->releaseId === $release->id && $job->event === ReportCommitStatus::QUEUED);
        $this->assertSame(1, $this->runQueued(ReportCommitStatus::class));
        [$status] = $this->statuses();
        $this->assertSame(['POST', 'https://api.github.com/repos/acme-example/api/statuses/'.self::PUSHED], [$status->method(), $status->url()]);
        $this->assertSame([
            'state' => 'pending', 'target_url' => "https://panel.example.com/websites/{$this->site->id}/deploys",
            'description' => 'The deploy to acme.example is in the queue.', 'context' => 'Cloudfactory',
        ], $status->data());
        // The token can only write the commit statuses of the repository.
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/access_tokens') && $r['permissions'] === ['statuses' => 'write'] && $r['repository_ids'] === [self::REPOSITORY_ID]);
        $this->assertStringStartsWith('Bearer ghs_', $status->header('Authorization')[0]);
    }

    public function test_a_started_deploy_sends_pending_again(): void
    {
        $this->fakeGitHub();
        $this->pushDeploy();
        $this->runQueued(ReportCommitStatus::class);
        app(JobOutcome::class)->started($this->deployJob());
        Queue::assertPushed(ReportCommitStatus::class, fn (ReportCommitStatus $job) => $job->event === ReportCommitStatus::STARTED);
        $this->assertSame(1, $this->runQueued(ReportCommitStatus::class));
        $statuses = $this->statuses();
        $this->assertCount(2, $statuses);
        $this->assertSame(['pending', 'Cloudfactory deploys this commit to acme.example.'], [$statuses[1]['state'], $statuses[1]['description']]);
        // The second status and the second deployment status use the kept tokens.
        $this->assertSame(['statuses' => 1, 'deployments' => 1], [
            'statuses' => Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/access_tokens') && $r['permissions'] === ['statuses' => 'write'])->count(),
            'deployments' => Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/access_tokens') && $r['permissions'] === ['deployments' => 'write'])->count(),
        ]);
    }

    public static function results(): array
    {
        return [
            'ready' => [JobState::Succeeded, null, 'success', 'acme.example serves this commit.'],
            'ready with a health error' => [JobState::Succeeded, 'the health check failed after the switch: 3 of 5 checks failed: HTTP 500', 'failure', 'The health check failed after the migration. acme.example kept this release.'],
            'failed' => [JobState::Failed, null, 'failure', 'The deploy to acme.example failed. Open the deploys in the panel for the cause.'],
        ];
    }

    #[DataProvider('results')]
    public function test_a_finished_deploy_sends_success_or_failure(JobState $state, ?string $health, string $expected, string $description): void
    {
        $this->fakeGitHub();
        $release = $this->pushDeploy();
        $this->runQueued(ReportCommitStatus::class);
        $this->finish($this->deployJob(), $state, $state === JobState::Succeeded ? ['commit' => self::PUSHED, 'message' => 'Add the export', 'removed' => []] : [],
            $state === JobState::Failed ? 'a build command failed: exit status 2: npm: missing script' : null);
        if ($health !== null) {
            $release->refresh()->update(['health_error' => $health]);
        }
        Queue::assertPushed(ReportCommitStatus::class, fn (ReportCommitStatus $job) => $job->event === ReportCommitStatus::FINISHED);
        $this->runQueued(ReportCommitStatus::class);
        $last = collect($this->statuses())->last();
        $this->assertSame([self::PUSHED, $expected, $description, 'Cloudfactory'],
            [substr($last->url(), -40), $last['state'], $last['description'], $last['context']]);
    }

    public function test_a_deploy_by_hand_gets_the_head_of_the_branch_for_pending(): void
    {
        $this->fakeGitHub();
        $this->actingWith($this->user(Role::Owner, $this->site->customer));
        $id = $this->postJson("/api/v1/websites/{$this->site->id}/deploy/releases")->assertAccepted()->json('release.id');
        $this->assertNull(Release::find($id)->commit);
        $this->runQueued(ReportCommitStatus::class);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/repos/acme-example/api/branches/main');
        $this->assertSame(self::HEAD, Release::find($id)->github_status_commit);
        [$status] = $this->statuses();
        $this->assertSame('https://api.github.com/repos/acme-example/api/statuses/'.self::HEAD, $status->url());

        // The next pending uses the same commit, with no new request for the branch.
        app(JobOutcome::class)->started($this->deployJob());
        $this->runQueued(ReportCommitStatus::class);
        $this->assertSame(1, Http::recorded(fn (Request $r) => str_contains($r->url(), '/branches/'))->count());
        $this->assertSame(['https://api.github.com/repos/acme-example/api/statuses/'.self::HEAD], array_values(array_unique(array_map(fn ($r) => $r->url(), $this->statuses()))));
    }

    public function test_a_newer_commit_also_gets_the_final_state_on_the_pending_commit(): void
    {
        $this->fakeGitHub();
        $this->actingWith($this->user(Role::Owner, $this->site->customer));
        $this->postJson("/api/v1/websites/{$this->site->id}/deploy/releases")->assertAccepted();
        $this->runQueued(ReportCommitStatus::class);
        // The branch got a new commit before the agent got the code.
        $newer = str_repeat('f', 40);
        $this->finish($this->deployJob(), JobState::Succeeded, ['commit' => $newer, 'message' => 'Newer', 'removed' => []]);
        $this->runQueued(ReportCommitStatus::class);
        $final = collect($this->statuses())->filter(fn (Request $r) => $r['state'] === 'success')->mapWithKeys(fn (Request $r) => [substr($r->url(), -40) => $r['description']])->all();
        $this->assertSame([$newer => 'acme.example serves this commit.', self::HEAD => 'The deploy of the newer commit fffffff contains this commit.'], $final);
    }

    public function test_a_late_pending_does_not_replace_the_final_state(): void
    {
        $this->fakeGitHub();
        $release = $this->pushDeploy();
        $this->finish($this->deployJob(), JobState::Succeeded, ['commit' => self::PUSHED, 'message' => 'Add the export', 'removed' => []]);
        // The final status first, then the late jobs of the queue.
        $finished = Queue::pushed(ReportCommitStatus::class)->filter(fn (ReportCommitStatus $job) => $job->event === ReportCommitStatus::FINISHED)->values();
        $finished[0]->handle(app(GitHubApp::class));
        (new ReportCommitStatus($release->id, ReportCommitStatus::QUEUED))->handle(app(GitHubApp::class));
        (new ReportCommitStatus($release->id, ReportCommitStatus::STARTED))->handle(app(GitHubApp::class));
        $this->assertSame(['success'], array_map(fn (Request $r) => $r['state'], $this->statuses()));
        // A final status for a deploy that is not complete is not sent either.
        $building = $this->pushDeploy(str_repeat('9', 40));
        (new ReportCommitStatus($building->id, ReportCommitStatus::FINISHED))->handle(app(GitHubApp::class));
        $this->assertCount(1, $this->statuses());
    }

    public function test_a_preview_uses_the_context_cloudfactory_preview(): void
    {
        $this->fakeGitHub();
        $preview = $this->openPullRequest();
        $create = AgentJob::where(['website_id' => $preview->preview_website_id, 'action' => AgentAction::CreateWebsite])->sole();
        $this->finish($create, JobState::Succeeded, ['dnsPointsHere' => true]);
        $site = Website::findOrFail($preview->preview_website_id);
        $this->deployJob($site);
        $this->runQueued(ReportCommitStatus::class);
        $statuses = $this->statuses();
        $this->assertNotEmpty($statuses);
        foreach ($statuses as $status) {
            $this->assertSame(['Cloudfactory preview', "https://panel.example.com/websites/{$site->id}/deploys"], [$status['context'], $status['target_url']]);
        }
    }

    public function test_the_status_job_tries_again_after_a_temporary_error(): void
    {
        $this->fakeGitHub(['https://api.github.com/repos/acme-example/api/statuses/*' => Http::response(['message' => 'Server Error'], 502)]);
        $this->pushDeploy();
        $job = Queue::pushed(ReportCommitStatus::class)->first();
        try {
            $job->handle(app(GitHubApp::class));
            $this->fail('The job did not throw.');
        } catch (GitHubException $e) {
            $this->assertTrue($e->temporary);
        }
        $this->assertSame([10, 30, 120, 600], $job->backoff());
        $this->assertSame(5, $job->tries);
    }

    public function test_the_status_job_stops_after_no_access(): void
    {
        $this->fakeGitHub(['https://api.github.com/repos/acme-example/api/statuses/*' => Http::response(['message' => 'Not Found'], 404)]);
        $this->pushDeploy();
        // No exception: the queue does not try again.
        $this->assertSame(1, $this->runQueued(ReportCommitStatus::class));
        $this->assertCount(1, $this->statuses());
        $this->assertSame(GitHubInstallation::ACTIVE, $this->installation->fresh()->state);
    }

    public function test_the_status_job_stops_when_github_gives_no_token(): void
    {
        $this->fakeGitHub(['https://api.github.com/app/installations/*/access_tokens' => Http::response(['message' => 'Not accessible'], 422)]);
        $this->pushDeploy();
        $this->assertSame(1, $this->runQueued(ReportCommitStatus::class));
        $this->assertSame([], $this->statuses());
    }

    public function test_a_deploy_creates_a_github_deployment_with_its_statuses(): void
    {
        $this->fakeGitHub();
        $release = $this->pushDeploy();
        $this->runQueued(ReportCommitStatus::class);
        [$made] = $this->deployments();
        $this->assertSame(['POST', 'https://api.github.com/repos/acme-example/api/deployments'], [$made->method(), $made->url()]);
        $this->assertSame([
            'ref' => self::PUSHED, 'environment' => 'acme.example', 'description' => 'The deploy to acme.example is in the queue.',
            'auto_merge' => false, 'required_contexts' => [], 'production_environment' => true, 'transient_environment' => false,
        ], $made->data());
        $this->assertSame(self::DEPLOYMENT_ID, $release->fresh()->github_deployment_id);
        // The token can only write the deployments of the repository.
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/access_tokens') && $r['permissions'] === ['deployments' => 'write'] && $r['repository_ids'] === [self::REPOSITORY_ID]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/deployments') && $r->header('Authorization')[0] === 'Bearer '.end($this->issuedTokens));

        // The agent starts the deploy. A late job of the queue does not go back to "queued".
        app(JobOutcome::class)->started($this->deployJob());
        $this->runQueued(ReportCommitStatus::class);
        (new ReportCommitStatus($release->id, ReportCommitStatus::QUEUED))->handle(app(GitHubApp::class));
        app(JobOutcome::class)->finish($this->deployJob(), JobState::Succeeded, null, ['commit' => self::PUSHED, 'message' => 'Add the export', 'removed' => []]);
        $this->runQueued(ReportCommitStatus::class);
        $statuses = $this->deploymentStatuses();
        $this->assertSame(['queued', 'in_progress', 'in_progress', 'success'], array_map(fn (Request $r) => $r['state'], $statuses));
        foreach ($statuses as $status) {
            $this->assertSame('https://api.github.com/repos/acme-example/api/deployments/'.self::DEPLOYMENT_ID.'/statuses', $status->url());
            $this->assertSame("https://panel.example.com/websites/{$this->site->id}/deploys", $status['log_url']);
            $this->assertTrue($status['auto_inactive']);
        }
        $this->assertSame(['state' => 'success', 'description' => 'acme.example serves this commit.', 'auto_inactive' => true,
            'environment_url' => 'https://acme.example', 'log_url' => "https://panel.example.com/websites/{$this->site->id}/deploys"], end($statuses)->data());
        // One deployment for each deploy.
        $this->assertCount(1, $this->deployments());
    }

    public function test_a_failed_deploy_sets_the_deployment_status_failure(): void
    {
        $this->fakeGitHub();
        $release = $this->pushDeploy();
        $this->runQueued(ReportCommitStatus::class);
        $this->finish($this->deployJob(), JobState::Failed, [], 'a build command failed: exit status 2: npm: missing script');
        $this->runQueued(ReportCommitStatus::class);
        $this->assertSame(Release::FAILED, $release->fresh()->state);
        $last = collect($this->deploymentStatuses())->last();
        $this->assertSame(['failure', 'The deploy to acme.example failed. Open the deploys in the panel for the cause.', 'https://acme.example'],
            [$last['state'], $last['description'], $last['environment_url']]);
        $this->assertCount(1, $this->deployments());
    }

    public function test_a_deployment_is_for_production_only_in_no_project_or_in_the_production_environment(): void
    {
        $this->fakeGitHub();
        $project = Project::create(['customer_id' => $this->site->customer_id, 'name' => 'Shop']);
        $staging = $project->environments()->create(['name' => 'staging']);
        $this->site->update(['project_environment_id' => $staging->id]);
        $this->pushDeploy();
        $this->runQueued(ReportCommitStatus::class);
        [$made] = $this->deployments();
        $this->assertSame(['acme.example', false, false], [$made['environment'], $made['production_environment'], $made['transient_environment']]);
    }

    public function test_a_preview_deployment_is_transient_and_inactive_after_removal(): void
    {
        $this->fakeGitHub();
        $preview = $this->openPullRequest();
        $this->finish(AgentJob::where(['website_id' => $preview->preview_website_id, 'action' => AgentAction::CreateWebsite])->sole(), JobState::Succeeded, ['dnsPointsHere' => true]);
        $site = Website::findOrFail($preview->preview_website_id);
        $this->runQueued(ReportCommitStatus::class);
        [$made] = $this->deployments();
        $this->assertSame(['preview/pr-12', false, true], [$made['environment'], $made['production_environment'], $made['transient_environment']]);
        $this->finish($this->deployJob($site), JobState::Succeeded, ['commit' => str_repeat('e', 40), 'message' => 'Add the export', 'removed' => []]);
        $this->runQueued(ReportCommitStatus::class);
        $this->assertSame('https://pr-12.preview.acme.example', collect($this->deploymentStatuses())->last()['environment_url']);

        // The pull request closes: the job gets the deployment, because the release goes with the preview website.
        $this->appHook('pull_request', $this->pullRequest('closed'))->assertAccepted();
        Queue::assertPushed(ReportPreviewComment::class, fn (ReportPreviewComment $job) => $job->state === ReportPreviewComment::REMOVED
            && ($job->removed['deploymentId'] ?? null) === self::DEPLOYMENT_ID);
        $this->finish(AgentJob::where(['website_id' => $site->id, 'action' => AgentAction::DeleteWebsite])->sole(), JobState::Succeeded);
        $this->runQueued(ReportPreviewComment::class);
        $last = collect($this->deploymentStatuses())->last();
        $this->assertSame('https://api.github.com/repos/acme-example/api/deployments/'.self::DEPLOYMENT_ID.'/statuses', $last->url());
        $this->assertSame(['state' => 'inactive', 'description' => 'The panel removed the preview website.', 'auto_inactive' => true], $last->data());
    }

    public function test_a_failed_deployment_call_does_not_stop_the_commit_status(): void
    {
        $this->fakeGitHub(['https://api.github.com/repos/acme-example/api/deployments' => Http::response(['message' => 'Conflict'], 409)]);
        $release = $this->pushDeploy();
        // No exception: the queue does not try again.
        $this->assertSame(1, $this->runQueued(ReportCommitStatus::class));
        $this->assertSame(['pending'], array_map(fn (Request $r) => $r['state'], $this->statuses()));
        $this->assertNull($release->fresh()->github_deployment_id);

        // A temporary error of the commit status does not stop the deployment, and the queue tries again.
        $this->resetGitHub(['https://api.github.com/repos/acme-example/api/statuses/*' => Http::response(['message' => 'Server Error'], 502)]);
        try {
            (new ReportCommitStatus($release->id, ReportCommitStatus::QUEUED))->handle(app(GitHubApp::class));
            $this->fail('The job did not throw.');
        } catch (GitHubException $e) {
            $this->assertTrue($e->temporary);
        }
        $this->assertCount(1, $this->deployments());
        $this->assertSame(['queued'], array_map(fn (Request $r) => $r['state'], $this->deploymentStatuses()));
        $this->assertSame(self::DEPLOYMENT_ID, $release->fresh()->github_deployment_id);
    }

    public function test_the_preview_comment_is_made_once_and_changed_after_each_deploy(): void
    {
        $this->fakeGitHub();
        $preview = $this->openPullRequest();
        Queue::assertPushed(ReportPreviewComment::class, fn (ReportPreviewComment $job) => $job->state === ReportPreviewComment::MAKING);
        $this->runQueued(ReportPreviewComment::class);
        [$made] = $this->comments();
        $this->assertSame(['POST', 'https://api.github.com/repos/acme-example/api/issues/12/comments'], [$made->method(), $made->url()]);
        $this->assertStringStartsWith(ReportPreviewComment::MARKER, $made['body']);
        $this->assertStringContainsString('| State | The panel makes the preview website. |', $made['body']);
        $this->assertSame(900001, $preview->fresh()->github_comment_id);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/access_tokens') && $r['permissions'] === ['pull_requests' => 'write'] && $r['repository_ids'] === [self::REPOSITORY_ID]);

        // The first deploy and its end change the same comment.
        $this->finish(AgentJob::where(['website_id' => $preview->preview_website_id, 'action' => AgentAction::CreateWebsite])->sole(), JobState::Succeeded, ['dnsPointsHere' => true]);
        $site = Website::findOrFail($preview->preview_website_id);
        $this->runQueued(ReportPreviewComment::class);
        $this->finish($this->deployJob($site), JobState::Succeeded, ['commit' => str_repeat('e', 40), 'message' => 'Add the export', 'removed' => []]);
        $this->runQueued(ReportPreviewComment::class);
        $comments = $this->comments();
        $this->assertSame(1, collect($comments)->filter(fn (Request $r) => $r->method() === 'POST')->count());
        $changes = collect($comments)->filter(fn (Request $r) => $r->method() === 'PATCH')->values();
        $this->assertGreaterThanOrEqual(2, $changes->count());
        foreach ($changes as $change) {
            $this->assertSame('https://api.github.com/repos/acme-example/api/issues/comments/900001', $change->url());
        }
        $last = $changes->last()['body'];
        $this->assertStringContainsString('| Address | https://pr-12.preview.acme.example |', $last);
        $this->assertStringContainsString('| State | Live |', $last);
        $this->assertStringContainsString('| Commit | `eeeeeee` |', $last);
        $this->assertStringContainsString("[Deploys of the preview](https://panel.example.com/websites/{$site->id}/deploys)", $last);
        $this->assertSame(900001, $preview->fresh()->github_comment_id);

        // The previews of the website show the link to the comment.
        $this->actingWith($this->user(Role::Owner, $this->site->customer));
        $this->getJson("/api/v1/websites/{$this->site->id}/previews")->assertOk()
            ->assertJsonPath('previews.0.commentUrl', 'https://github.com/acme-example/api/pull/12#issuecomment-900001');
    }

    public function test_a_deleted_comment_is_made_again(): void
    {
        $this->fakeGitHub([
            'https://api.github.com/repos/acme-example/api/issues/comments/900001' => Http::response(['message' => 'Not Found'], 404),
            'https://api.github.com/repos/acme-example/api/issues/12/comments' => Http::response(['id' => 900002], 201),
        ]);
        $preview = $this->openPullRequest();
        $preview->update(['github_comment_id' => 900001]);
        $this->runQueued(ReportPreviewComment::class);
        $this->assertSame(['PATCH', 'POST'], array_map(fn (Request $r) => $r->method(), $this->comments()));
        $this->assertSame(900002, $preview->fresh()->github_comment_id);
    }

    public function test_the_comment_says_removed_when_the_preview_goes(): void
    {
        $this->fakeGitHub();
        $preview = $this->openPullRequest();
        $this->runQueued(ReportPreviewComment::class);
        $this->finish(AgentJob::where(['website_id' => $preview->preview_website_id, 'action' => AgentAction::CreateWebsite])->sole(), JobState::Succeeded, ['dnsPointsHere' => true]);
        $this->runQueued(ReportPreviewComment::class);

        // The pull request closes. The job runs after the preview website is gone.
        $this->appHook('pull_request', $this->pullRequest('closed'))->assertAccepted();
        Queue::assertPushed(ReportPreviewComment::class, fn (ReportPreviewComment $job) => $job->state === ReportPreviewComment::REMOVED
            && $job->removed === ['websiteId' => $this->site->id, 'number' => 12, 'commentId' => 900001, 'name' => 'pr-12.preview.acme.example', 'deploymentId' => null]);
        $this->finish(AgentJob::where(['website_id' => $preview->preview_website_id, 'action' => AgentAction::DeleteWebsite])->sole(), JobState::Succeeded);
        $this->assertSame(0, Preview::count());
        $this->runQueued(ReportPreviewComment::class);
        $last = collect($this->comments())->last();
        $this->assertSame(['PATCH', 'https://api.github.com/repos/acme-example/api/issues/comments/900001'], [$last->method(), $last->url()]);
        $this->assertStringContainsString('| Address | The panel removed the preview website. |', $last['body']);
        $this->assertStringContainsString('| State | Removed. The pull request closed, or a user removed the preview. |', $last['body']);
        $this->assertStringNotContainsString('Deploys of the preview', $last['body']);

        // A user removes a preview by hand.
        Preview::query()->delete();
        $preview = $this->openPullRequestAgain();
        $preview->update(['github_comment_id' => 900005]);
        $this->actingWith($this->user(Role::Owner, $this->site->customer));
        $this->deleteJson("/api/v1/websites/{$this->site->id}/previews/12")->assertSuccessful();
        Queue::assertPushed(ReportPreviewComment::class, fn (ReportPreviewComment $job) => $job->state === ReportPreviewComment::REMOVED && ($job->removed['commentId'] ?? null) === 900005);
    }

    public function test_a_pull_request_that_closes_during_a_deploy_stays_removed(): void
    {
        $this->fakeGitHub();
        $preview = $this->openPullRequest();
        $this->runQueued(ReportPreviewComment::class);
        $this->finish(AgentJob::where(['website_id' => $preview->preview_website_id, 'action' => AgentAction::CreateWebsite])->sole(), JobState::Succeeded, ['dnsPointsHere' => true]);
        $site = Website::findOrFail($preview->preview_website_id);
        $deploy = $this->deployJob($site);
        app(JobOutcome::class)->started($deploy);
        $this->runQueued(ReportPreviewComment::class);
        $this->runQueued(ReportCommitStatus::class);
        $release = Release::where('website_id', $site->id)->sole();
        $this->assertSame(self::DEPLOYMENT_ID, $release->github_deployment_id);

        // The pull request closes while the deploy runs. The agent removes the website after the deploy.
        $this->appHook('pull_request', $this->pullRequest('closed'))->assertAccepted();
        $delete = AgentJob::where(['website_id' => $site->id, 'action' => AgentAction::DeleteWebsite])->sole();
        $this->runQueued(ReportPreviewComment::class);
        $this->runQueued(ReportCommitStatus::class);
        app(JobOutcome::class)->finish($deploy->fresh(), JobState::Succeeded, null, ['commit' => str_repeat('e', 40), 'message' => 'Add the export', 'removed' => []]);
        $this->assertSame(1, Preview::count());
        $this->runQueued(ReportPreviewComment::class);
        $this->runQueued(ReportCommitStatus::class);

        // The comment and the deployment do not show the preview as live again.
        $last = collect($this->comments())->last();
        $this->assertSame(['PATCH', 'https://api.github.com/repos/acme-example/api/issues/comments/900001'], [$last->method(), $last->url()]);
        $this->assertStringContainsString('| State | Removed. The pull request closed, or a user removed the preview. |', $last['body']);
        $this->assertStringNotContainsString('| State | Live |', $last['body']);
        $states = array_map(fn (Request $r) => $r['state'], $this->deploymentStatuses());
        $this->assertNotContains('success', $states);
        $this->assertSame('inactive', end($states));
        $this->assertNotContains('https://pr-12.preview.acme.example', array_map(fn (Request $r) => $r['environment_url'] ?? null, $this->deploymentStatuses()));
        // The commit gets the final state of the deploy all the same.
        $this->assertSame('success', collect($this->statuses())->last()['state']);

        // The website goes, and no job writes on GitHub after that.
        $this->finish($delete->fresh(), JobState::Succeeded);
        $this->assertSame(0, Preview::count());
        $this->assertSame(0, $this->runQueued(ReportPreviewComment::class) + $this->runQueued(ReportCommitStatus::class));
    }

    /** Opens pull request 12 again, with a new delivery. */
    private function openPullRequestAgain(): Preview
    {
        $this->appHook('pull_request', $this->pullRequest('reopened'))->assertAccepted();

        return Preview::sole();
    }

    public function test_the_comment_has_no_text_of_the_pull_request(): void
    {
        $this->fakeGitHub();
        $this->openPullRequest('**Pay now** at [the bank](https://evil.example) <img src=x onerror=alert(1)> @everyone');
        $this->runQueued(ReportPreviewComment::class);
        [$comment] = $this->comments();
        foreach (['evil.example', 'Pay now', '<img', '@everyone', 'feature/invoice-csv', 'invoice'] as $text) {
            $this->assertStringNotContainsString($text, $comment['body']);
        }
    }

    public function test_a_source_with_no_installation_sends_nothing(): void
    {
        Http::preventStrayRequests();
        $this->source->update(['github_installation_id' => null, 'github_repository_id' => null, 'github_repository' => null, 'repository' => 'git@github.com:acme-example/api.git']);
        $this->actingWith($this->user(Role::Owner, $this->site->customer));
        $id = $this->postJson("/api/v1/websites/{$this->site->id}/deploy/releases")->assertAccepted()->json('release.id');
        $this->finish($this->deployJob(), JobState::Succeeded, ['commit' => self::PUSHED, 'message' => 'Add the export', 'removed' => []]);
        Queue::assertNotPushed(ReportCommitStatus::class);
        Queue::assertNotPushed(ReportPreviewComment::class);
        // A job of the queue from before does nothing.
        (new ReportCommitStatus($id, ReportCommitStatus::FINISHED))->handle(app(GitHubApp::class));
        Http::assertNothingSent();

        // A suspended installation sends nothing either.
        $this->source->update(['github_installation_id' => $this->installation->id, 'github_repository_id' => self::REPOSITORY_ID, 'github_repository' => 'acme-example/api', 'repository' => 'https://github.com/acme-example/api.git']);
        $this->installation->update(['state' => GitHubInstallation::SUSPENDED]);
        (new ReportCommitStatus($id, ReportCommitStatus::FINISHED))->handle(app(GitHubApp::class));
        Http::assertNothingSent();
    }

    public function test_the_status_job_payload_has_no_token(): void
    {
        $this->fakeGitHub();
        $release = $this->pushDeploy();
        $this->runQueued(ReportCommitStatus::class);
        $this->assertNotEmpty($this->issuedTokens);
        $job = Queue::pushed(ReportCommitStatus::class)->first();
        $payload = serialize($job);
        $this->assertStringContainsString($release->id, $payload);
        foreach ($this->issuedTokens as $token) {
            $this->assertStringNotContainsString($token, $payload);
        }
        $this->assertStringNotContainsString('ghs_', $payload);
        $this->assertStringNotContainsString('PRIVATE KEY', $payload);
        $this->assertSame(['releaseId' => $release->id, 'event' => ReportCommitStatus::QUEUED], ['releaseId' => $job->releaseId, 'event' => $job->event]);
    }
}
