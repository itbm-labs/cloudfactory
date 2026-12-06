<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\TeamRole;
use App\Jobs\ReportCommitStatus;
use App\Jobs\ReportPreviewComment;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\GitHubApp as GitHubAppRecord;
use App\Models\GitHubInstallation;
use App\Models\GitSource;
use App\Models\Release;
use App\Models\User;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\Git\GitHubApp;
use App\Services\Git\GitHubException;
use App\Services\JobOutcome;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\GitHub;
use Tests\TestCase;

/**
 * The Git sources with a GitHub account (GitHubSources, docs/github-app.md): the repository of
 * the account, the token of a deploy that the panel adds when it sends the job, and the branch
 * check through the GitHub API. A source with no account deploys as before.
 */
class GitHubDeployTest extends TestCase
{
    use GitHub;

    private const AGENT = 'https://web-1.internal:7443/cloudfactory.agent.v1.AgentService/';

    private GitHubAppRecord $githubApp;

    private Website $site;

    private GitHubInstallation $installation;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        $this->githubApp = $this->githubApp();
        $this->site = $this->website($this->customer(), $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]), $this->image());
        $this->installation = $this->githubInstallation($this->githubApp, $this->site->customer);
        $this->owner = $this->actingWith($this->user(Role::Owner, $this->site->customer));
    }

    /** Connects the website to acme-example/api of the installation. */
    private function connectGitHub(array $more = []): TestResponse
    {
        return $this->putJson("/api/v1/websites/{$this->site->id}/deploy", $more + [
            'githubInstallationId' => $this->installation->id, 'repository' => 'acme-example/api', 'branch' => 'main',
        ]);
    }

    /** Fakes GitHub and the agent of the server. The agent accepts each job. */
    private function fakeGitHubAndAgent(array $more = []): void
    {
        $this->fakeGitHub($more + [
            // Each stub that agrees with a request runs, so this one reads no field that can be missing.
            self::AGENT.'*' => fn (Request $r) => Http::response(['jobId' => $r->data()['jobId'] ?? null]),
        ]);
    }

    private function startDeploy(): AgentJob
    {
        $id = $this->postJson("/api/v1/websites/{$this->site->id}/deploy/releases")->assertAccepted()->json('job.id');

        return AgentJob::findOrFail($id);
    }

    private function send(AgentJob $job): void
    {
        (new SendJobToAgent($job->id))->handle(app(AgentClient::class));
    }

    private function finish(AgentJob $job, JobState $state, array $result = [], ?string $error = null): void
    {
        app(JobOutcome::class)->started($job);
        app(JobOutcome::class)->finish($job, $state, $error, $result);
    }

    /** The requests to the agent for a deploy. */
    private function agentDeploys(): array
    {
        return Http::recorded(fn (Request $r) => $r->url() === self::AGENT.'Deploy')->map(fn ($pair) => $pair[0])->values()->all();
    }

    public function test_a_git_source_takes_an_installation_and_owner_name(): void
    {
        $this->fakeGitHub();
        $source = $this->connectGitHub()->assertOk()->json('source');
        $this->assertSame([
            'installationId' => $this->installation->id, 'account' => 'acme-example', 'repository' => 'acme-example/api',
            'repositoryUrl' => 'https://github.com/acme-example/api', 'state' => 'active',
        ], $source['github']);
        $this->assertSame(['https://github.com/acme-example/api.git', null, null, null], [$source['repository'], $source['deployKey'], $source['webhookUrl'], $source['webhookSecret']]);
        $row = GitSource::sole();
        $this->assertSame(['https://github.com/acme-example/api.git', $this->installation->id, self::REPOSITORY_ID, 'acme-example/api', 'main'],
            [$row->repository, $row->github_installation_id, $row->github_repository_id, $row->github_repository, $row->branch]);
        // The panel reads the repository with a token for the metadata, and the branch with a
        // token that can only read the repository.
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/access_tokens') && $r['permissions'] === ['metadata' => 'read'] && ! isset($r['repository_ids']));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/access_tokens') && $r['permissions'] === ['contents' => 'read'] && ($r->data()['repository_ids'] ?? null) === [self::REPOSITORY_ID]);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->url() === 'https://api.github.com/repos/acme-example/api/branches/main');

        // The address of the repository is also correct. The same repository and branch make no request.
        $sent = Http::recorded()->count();
        $this->connectGitHub(['repository' => 'https://github.com/acme-example/api.git', 'buildCommands' => ['composer install --no-dev']])->assertOk()
            ->assertJsonPath('source.github.repository', 'acme-example/api')->assertJsonPath('source.buildCommands', ['composer install --no-dev']);
        $this->assertSame($sent, Http::recorded()->count());
        $this->assertSame(1, AuditEntry::where('action', 'Connected Git repository')->count());

        // A repository of a different Git host with no GitHub account: the deploy key again.
        $this->putJson("/api/v1/websites/{$this->site->id}/deploy", ['githubInstallationId' => null, 'repository' => 'git@gitlab.com:acme/shop.git', 'branch' => 'main'])->assertOk()
            ->assertJsonPath('source.github', null)->assertJsonPath('source.deployKey', $row->public_key)->assertJsonPath('source.repository', 'git@gitlab.com:acme/shop.git');
        $this->assertSame([null, null, null], [GitSource::sole()->github_installation_id, GitSource::sole()->github_repository_id, GitSource::sole()->github_repository]);
        // "OWNER/NAME" needs a GitHub account.
        $this->putJson("/api/v1/websites/{$this->site->id}/deploy", ['repository' => 'acme-example/api', 'branch' => 'main'])->assertJsonValidationErrors('repository');
    }

    public function test_a_git_source_refuses_an_installation_of_a_different_customer(): void
    {
        $other = $this->customer(attributes: ['name' => 'Globex', 'email' => 'it@globex.example']);
        $foreign = $this->githubInstallation($this->githubApp, $other, ['installation_id' => 55500002, 'account_id' => 7300002, 'account_login' => 'globex']);
        $this->fakeGitHub();
        $text = 'Select a GitHub account that is connected to the customer of this website.';
        // The same text for an account of a different customer and for an ID that does not exist.
        $this->connectGitHub(['githubInstallationId' => $foreign->id, 'repository' => 'globex/api'])->assertJsonValidationErrors(['githubInstallationId' => $text]);
        $this->connectGitHub(['githubInstallationId' => '01jz0000000000000000000000', 'repository' => 'acme-example/api'])->assertJsonValidationErrors(['githubInstallationId' => $text]);
        $this->assertSame(0, GitSource::count());
        Http::assertNothingSent();

        // An administrator cannot connect the account of a different customer to the website either.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        $this->connectGitHub(['githubInstallationId' => $foreign->id, 'repository' => 'globex/api'])->assertJsonValidationErrors(['githubInstallationId' => $text]);
        Http::assertNothingSent();
    }

    public function test_a_git_source_refuses_a_repository_of_a_different_account(): void
    {
        $this->fakeGitHub([
            'https://api.github.com/repos/acme-example/moved' => Http::response(self::repositoryAnswer(['id' => 810000009, 'full_name' => 'acme-example/moved', 'owner' => ['id' => 999, 'login' => 'mallory', 'type' => 'User']])),
        ]);
        $this->connectGitHub(['repository' => 'globex/api'])->assertJsonValidationErrors(['repository' => 'The repository must belong to the GitHub account acme-example.']);
        $this->connectGitHub(['repository' => 'https://github.com/globex/api.git'])->assertJsonValidationErrors(['repository' => 'The repository must belong to the GitHub account acme-example.']);
        foreach (['acme-example', 'acme-example/api/extra', '../api', 'git@github.com:acme-example/api.git'] as $repository) {
            $this->connectGitHub(['repository' => $repository])->assertJsonValidationErrors(['repository' => 'Enter the repository as OWNER/NAME, for example acme/shop.']);
        }
        Http::assertNothingSent();
        // GitHub gives a repository of a different owner, for example after a transfer.
        $this->connectGitHub(['repository' => 'acme-example/moved'])->assertJsonValidationErrors(['repository' => 'The GitHub App has no access to the repository acme-example/moved.']);
        $this->assertSame(0, GitSource::count());
    }

    public function test_a_git_source_refuses_a_repository_that_the_app_cannot_read(): void
    {
        $this->fakeGitHub(['https://api.github.com/repos/acme-example/secret' => Http::response(['message' => 'Not Found'], 404)]);
        $this->connectGitHub(['repository' => 'acme-example/secret'])
            ->assertJsonValidationErrors(['repository' => 'The GitHub App has no access to the repository acme-example/secret. Give the app access to it on GitHub.']);
        $this->assertSame(0, GitSource::count());
    }

    public function test_a_git_source_refuses_a_branch_that_is_not_in_the_repository(): void
    {
        $this->fakeGitHub(['https://api.github.com/repos/acme-example/api/branches/missing' => Http::response(['message' => 'Branch not found'], 404)]);
        $this->connectGitHub(['branch' => 'missing'])->assertJsonValidationErrors(['branch' => 'The branch missing is not in the repository acme-example/api.']);
        $this->connectGitHub(['branch' => '--upload-pack=x'])->assertJsonValidationErrors('branch');
        $this->assertSame(0, GitSource::count());
    }

    public function test_the_job_has_no_token_and_the_request_to_the_agent_has_one(): void
    {
        $this->fakeGitHubAndAgent();
        $this->connectGitHub()->assertOk();
        $before = $this->tokenRequests();
        $job = $this->startDeploy();
        // The panel makes the job with no token, and asks GitHub for no token yet.
        $this->assertSame($before, $this->tokenRequests());
        $this->assertSame(['https://github.com/acme-example/api.git', 'main'], [$job->payload['repository'], $job->payload['branch']]);
        $this->assertArrayNotHasKey('gitToken', $job->payload);
        $this->assertStringNotContainsString('ghs_', (string) DB::table('agent_jobs')->where('id', $job->id)->value('payload'));

        $this->send($job);
        $this->assertSame($before + 1, $this->tokenRequests());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/app/installations/'.self::INSTALLATION.'/access_tokens')
            && ($r->data()['repository_ids'] ?? null) === [self::REPOSITORY_ID] && $r['permissions'] === ['contents' => 'read']);
        $token = end($this->issuedTokens);
        [$request] = $this->agentDeploys();
        $this->assertSame([$token, 'https://github.com/acme-example/api.git', '', $job->id], [$request['gitToken'], $request['repository'], $request['deployKey'], $request['jobId']]);
        $this->assertSame(JobState::Running, $job->fresh()->state);

        // The token is not in the database and not in a job of the queue.
        $this->assertStringNotContainsString($token, json_encode(DB::table('agent_jobs')->get()));
        $this->assertStringNotContainsString($token, json_encode(DB::table('releases')->get()));
        $this->assertStringNotContainsString($token, json_encode(DB::table('git_sources')->get()));
        Queue::assertPushed(SendJobToAgent::class);
        foreach (Queue::pushedJobs() as $jobs) {
            foreach ($jobs as $pushed) {
                $this->assertStringNotContainsString('ghs_', serialize($pushed['job']));
            }
        }
        // The answer of the panel has no token.
        $this->assertStringNotContainsString('ghs_', $this->getJson("/api/v1/websites/{$this->site->id}/deploy")->assertOk()->getContent());
        $this->assertStringNotContainsString('ghs_', $this->getJson("/api/v1/jobs/{$job->id}")->getContent());
    }

    public function test_each_send_of_the_job_gets_a_new_token(): void
    {
        $this->fakeGitHubAndAgent();
        $this->connectGitHub()->assertOk();
        $job = $this->startDeploy();
        $before = $this->tokenRequests();
        $this->send($job);
        // The agent has no news of the job: the panel sends it again, with a new token.
        $this->assertTrue(app(JobOutcome::class)->queueAgain($job->fresh()));
        $this->send($job);
        $this->assertSame($before + 2, $this->tokenRequests());
        $tokens = array_map(fn (Request $r) => $r['gitToken'], $this->agentDeploys());
        $this->assertCount(2, $tokens);
        $this->assertNotSame($tokens[0], $tokens[1]);
        $this->assertSame(array_slice($this->issuedTokens, -2), $tokens);
    }

    public function test_a_token_error_fails_the_job_with_a_text_for_the_customer(): void
    {
        $refuse = false;
        $this->fakeGitHubAndAgent([
            'https://api.github.com/app/installations/*/access_tokens' => function (Request $r) use (&$refuse) {
                return $refuse
                    ? Http::response(['message' => 'There is at least one repository that does not exist or is not accessible to the parent installation.'], 422)
                    : Http::response($this->tokenAnswer($r), 201);
            },
        ]);
        $this->connectGitHub()->assertOk();
        $job = $this->startDeploy();
        $refuse = true;
        $this->send($job);
        $text = SendJobToAgent::GITHUB_ERROR.'The GitHub App has no access to the repository acme-example/api. Give the app access to it on GitHub.';
        $this->assertSame([JobState::Failed, $text], [$job->fresh()->state, $job->fresh()->error]);
        $this->assertSame([], $this->agentDeploys());
        // The owner sees the text on the release. The text has no secret.
        $this->getJson("/api/v1/websites/{$this->site->id}/deploy")->assertJsonPath('releases.0.state', 'failed')->assertJsonPath('releases.0.error', $text);
        $this->assertStringNotContainsString('PRIVATE KEY', $text);
        // The installation stays active: the customer gives the app access on GitHub.
        $this->assertSame(GitHubInstallation::ACTIVE, $this->installation->fresh()->state);
    }

    public function test_a_temporary_token_error_tries_again(): void
    {
        $fail = false;
        $this->fakeGitHubAndAgent([
            'https://api.github.com/app/installations/*/access_tokens' => function (Request $r) use (&$fail) {
                return $fail ? Http::response(['message' => 'Server Error'], 502) : Http::response($this->tokenAnswer($r), 201);
            },
        ]);
        $this->connectGitHub()->assertOk();
        $job = $this->startDeploy();
        $fail = true;
        try {
            $this->send($job);
            $this->fail('The send did not throw.');
        } catch (GitHubException $e) {
            $this->assertTrue($e->temporary);
        }
        // The job stays in the queue, and the queue tries again.
        $this->assertSame(JobState::Queued, $job->fresh()->state);
        $this->assertSame([], $this->agentDeploys());
        $fail = false;
        $this->send($job);
        $this->assertCount(1, $this->agentDeploys());
        $this->assertSame(JobState::Running, $job->fresh()->state);

        // After the last attempt, the job fails with the text of GitHub.
        $this->finish($job->fresh(), JobState::Succeeded, ['commit' => self::HEAD, 'message' => 'First', 'removed' => []]);
        $this->travel(1)->minutes();
        $second = $this->startDeploy();
        (new SendJobToAgent($second->id))->failed(new GitHubException('unavailable', GitHubApp::TEXTS['unavailable'], true));
        $this->assertSame([JobState::Failed, SendJobToAgent::GITHUB_ERROR.GitHubApp::TEXTS['unavailable']], [$second->fresh()->state, $second->fresh()->error]);
    }

    public function test_a_website_of_a_different_customer_cannot_use_the_installation(): void
    {
        $this->fakeGitHubAndAgent();
        $this->connectGitHub()->assertOk();
        $job = $this->startDeploy();
        $before = $this->tokenRequests();
        // The website moves to a different customer. The installation stays with its customer.
        $other = $this->customer(attributes: ['name' => 'Globex', 'email' => 'it@globex.example']);
        DB::table('websites')->where('id', $this->site->id)->update(['customer_id' => $other->id]);
        try {
            app(GitHubApp::class)->deployToken(GitSource::sole());
            $this->fail('The panel gave a token.');
        } catch (GitHubException $e) {
            $this->assertSame(['wrong_customer', GitHubApp::TEXTS['wrong_customer']], [$e->reason, $e->getMessage()]);
        }
        $this->send($job);
        $this->assertSame([JobState::Failed, SendJobToAgent::GITHUB_ERROR.GitHubApp::TEXTS['wrong_customer']], [$job->fresh()->state, $job->fresh()->error]);
        $this->assertSame($before, $this->tokenRequests());
        $this->assertSame([], $this->agentDeploys());
    }

    public function test_a_suspended_installation_cannot_deploy(): void
    {
        $this->fakeGitHub();
        $this->connectGitHub()->assertOk();
        $this->installation->update(['state' => GitHubInstallation::SUSPENDED]);
        $sent = Http::recorded()->count();
        $this->postJson("/api/v1/websites/{$this->site->id}/deploy/releases")
            ->assertJsonValidationErrors(['repository' => 'The GitHub App is suspended on the GitHub account acme-example. Unsuspend it on GitHub.']);
        $this->getJson("/api/v1/websites/{$this->site->id}/deploy")->assertJsonPath('source.github.state', 'suspended');
        $this->installation->update(['state' => GitHubInstallation::REMOVED]);
        $this->postJson("/api/v1/websites/{$this->site->id}/deploy/releases")
            ->assertJsonValidationErrors(['repository' => 'The GitHub App is not installed on the GitHub account acme-example now. Connect the account again.']);
        // The source cannot select the account again until it is active.
        $this->connectGitHub(['branch' => 'develop'])->assertJsonValidationErrors('githubInstallationId');
        $this->assertSame(0, Release::count());
        $this->assertSame(0, AgentJob::where('action', AgentAction::Deploy)->count());
        $this->assertSame($sent, Http::recorded()->count());
    }

    public function test_the_branch_check_of_a_github_source_reads_the_branch_on_github(): void
    {
        $head = self::HEAD;
        $missing = false;
        $this->fakeGitHubAndAgent([
            'https://api.github.com/repos/acme-example/api/branches/main' => function () use (&$missing, &$head) {
                return $missing ? Http::response(['message' => 'Branch not found'], 404) : Http::response(['name' => 'main', 'commit' => ['sha' => $head]]);
            },
        ]);
        $this->connectGitHub(['trigger' => 'schedule'])->assertOk();
        $reads = fn () => Http::recorded(fn (Request $r) => $r->url() === 'https://api.github.com/repos/acme-example/api/branches/main')->count();
        $before = $reads();
        $this->artisan('cloudfactory:check-branches')->assertSuccessful();
        $this->assertSame($before + 1, $reads());
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/CheckBranches'));
        // The token of the check can only read the repository.
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/repos/acme-example/api/branches/main' && str_starts_with($r->header('Authorization')[0] ?? '', 'Bearer ghs_'));
        $release = Release::sole();
        $this->assertSame([self::HEAD, 'schedule', 'building'], [$release->commit, $release->trigger, $release->state]);
        $this->assertSame(1, AuditEntry::where('action', 'Started deploy from branch check')->where('customer_id', $this->site->customer_id)->count());
        $this->finish(AgentJob::where('action', AgentAction::Deploy)->sole(), JobState::Succeeded, ['commit' => self::HEAD, 'message' => 'First', 'removed' => []]);

        // The same commit: no deploy. A new commit: a deploy.
        $this->travel(5)->minutes();
        $this->artisan('cloudfactory:check-branches');
        $this->assertSame(1, Release::count());
        $head = str_repeat('d', 40);
        $this->travel(5)->minutes();
        $this->artisan('cloudfactory:check-branches');
        $this->assertSame([2, $head], [Release::count(), Release::latest('created_at')->orderByDesc('id')->first()->commit]);
        $this->finish(AgentJob::where('action', AgentAction::Deploy)->latest('created_at')->orderByDesc('id')->first(), JobState::Succeeded, ['commit' => $head, 'message' => 'Second', 'removed' => []]);

        // The branch is not on GitHub now: the owner sees the error of the check.
        $missing = true;
        $this->travel(5)->minutes();
        $this->artisan('cloudfactory:check-branches');
        $this->getJson("/api/v1/websites/{$this->site->id}/deploy")->assertJsonPath('source.checkError', 'The branch main is not in the repository acme-example/api.');
        $this->assertSame(2, Release::count());
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/CheckBranches'));
    }

    public function test_the_ssh_source_still_uses_the_deploy_key_and_the_agent_check(): void
    {
        $this->fakeGitHubAndAgent([
            self::AGENT.'CheckBranches' => fn () => Http::response(['heads' => [['websiteId' => $this->site->id, 'commit' => self::HEAD]]]),
        ]);
        // The customer has a GitHub account, but the website deploys with a deploy key.
        $source = $this->putJson("/api/v1/websites/{$this->site->id}/deploy", ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main', 'trigger' => 'schedule'])
            ->assertOk()->assertJsonPath('source.github', null)->json('source');
        $this->assertStringStartsWith('ssh-ed25519 ', $source['deployKey']);
        $this->artisan('cloudfactory:check-branches')->assertSuccessful();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/CheckBranches') && str_starts_with($r['checks'][0]['deployKey'], '-----BEGIN OPENSSH PRIVATE KEY-----'));
        $job = AgentJob::where('action', AgentAction::Deploy)->sole();
        $this->send($job);
        [$request] = $this->agentDeploys();
        $this->assertSame('git@github.com:acme/shop.git', $request['repository']);
        $this->assertStringStartsWith('-----BEGIN OPENSSH PRIVATE KEY-----', $request['deployKey']);
        $this->assertArrayNotHasKey('gitToken', $request->data());
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.github.com/') || str_starts_with($r->url(), 'https://github.com/'));
        Queue::assertNotPushed(ReportCommitStatus::class);
    }

    public function test_a_github_outage_does_not_delay_the_branch_checks_of_other_sources(): void
    {
        $order = [];
        $this->fakeGitHubAndAgent([
            'https://api.github.com/*' => function (Request $r) use (&$order) {
                $order[] = 'github';

                return (Http::failedConnection())($r);
            },
            self::AGENT.'CheckBranches' => function () use (&$order) {
                $order[] = 'agent';

                return Http::response(['heads' => [['websiteId' => $this->site->id, 'commit' => self::HEAD]]]);
            },
        ]);
        // Three websites deploy from GitHub with the app, and one with a deploy key.
        $this->putJson("/api/v1/websites/{$this->site->id}/deploy", ['repository' => 'git@gitlab.com:acme/shop.git', 'branch' => 'main', 'trigger' => 'schedule'])->assertOk();
        $sources = collect(['api.acme.example', 'blog.acme.example', 'docs.acme.example'])->map(fn (string $name) => $this->githubSource(
            $this->website($this->site->customer, $this->site->server, $this->site->image, $name), $this->installation, ['trigger' => GitSource::SCHEDULE]));

        $this->artisan('cloudfactory:check-branches')->assertSuccessful();
        // The agent checks first. After the first source, the panel does not wait for GitHub again in this run.
        $this->assertSame(['agent', 'github'], $order);
        $this->assertSame(1, Release::where('website_id', $this->site->id)->count());
        foreach ($sources as $source) {
            $source->refresh();
            $this->assertNotNull($source->checked_at);
            $this->assertSame(GitHubApp::TEXTS['unavailable'], $source->check_error);
        }
        $this->assertSame(1, Release::count());
    }

    public function test_the_per_source_webhook_ignores_a_source_with_an_installation(): void
    {
        $this->fakeGitHub();
        $source = $this->putJson("/api/v1/websites/{$this->site->id}/deploy", ['repository' => 'git@github.com:acme-example/api.git', 'branch' => 'main', 'trigger' => 'webhook'])->assertOk()->json('source');
        $url = (string) parse_url($source['webhookUrl'], PHP_URL_PATH);
        $this->connectGitHub(['trigger' => 'webhook'])->assertOk()->assertJsonPath('source.webhookUrl', null);
        $this->app['auth']->forgetGuards();
        $json = (string) json_encode(self::pushEvent());
        $this->call('POST', $url, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_GITHUB_EVENT' => 'push',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $json, $source['webhookSecret']),
        ], $json)->assertOk()->assertJsonPath('status', 'ignored')
            ->assertJsonPath('message', 'This website gets the events of GitHub from the GitHub App. Remove this webhook from the repository.');
        $this->assertSame(0, Release::count());
        // A wrong signature is still refused.
        $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_GITHUB_EVENT' => 'push', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.str_repeat('0', 64)], $json)->assertUnauthorized();
    }

    public function test_a_source_with_an_installation_has_no_new_webhook(): void
    {
        $this->fakeGitHub();
        $this->connectGitHub()->assertOk();
        $token = GitSource::sole()->webhook_token;
        $this->postJson("/api/v1/websites/{$this->site->id}/deploy/webhook")
            ->assertJsonValidationErrors(['trigger' => 'This website gets the events of GitHub from the GitHub App. It has no webhook address of its own.']);
        $this->assertSame($token, GitSource::sole()->webhook_token);
    }

    public function test_a_member_with_a_list_of_websites_cannot_change_the_github_account_or_repository(): void
    {
        $this->fakeGitHub();
        $this->connectGitHub()->assertOk();
        $member = $this->user(Role::Owner, $this->site->customer);
        $member->forceFill(['team_role' => TeamRole::Collaborator, 'limited_websites' => true])->save();
        $member->websites()->sync([$this->site->id]);
        $this->app['auth']->forgetGuards();
        $this->actingWith($member);
        // The member can change the branch and the build commands of the repository.
        $this->connectGitHub(['branch' => 'develop', 'buildCommands' => ['npm ci']])->assertOk()->assertJsonPath('source.branch', 'develop');
        $this->connectGitHub(['repository' => 'acme-example/storefront'])->assertForbidden();
        $this->putJson("/api/v1/websites/{$this->site->id}/deploy", ['githubInstallationId' => null, 'repository' => 'git@github.com:acme/shop.git', 'branch' => 'main'])->assertForbidden();
        $this->assertSame('acme-example/api', GitSource::sole()->github_repository);
    }

    public function test_a_preview_copies_the_installation_of_the_source(): void
    {
        $this->fakeGitHub();
        $this->connectGitHub()->assertOk();
        $this->putJson("/api/v1/websites/{$this->site->id}/previews", ['enabled' => true, 'domain' => 'preview.acme.example'])->assertOk();
        $event = [
            'action' => 'opened', 'number' => 12,
            'pull_request' => [
                'number' => 12, 'title' => 'Add the CSV export', 'html_url' => 'https://github.com/acme-example/api/pull/12',
                'head' => ['ref' => 'feature/invoice-csv', 'sha' => str_repeat('e', 40), 'repo' => ['full_name' => 'acme-example/api']],
                'base' => ['ref' => 'main', 'repo' => ['full_name' => 'acme-example/api']],
            ],
            'repository' => ['id' => self::REPOSITORY_ID, 'full_name' => 'acme-example/api'],
            'installation' => ['id' => self::INSTALLATION],
        ];
        $answer = $this->appHook('pull_request', $event)->assertAccepted()->assertJsonPath('websites.0.status', 'started')->json('websites.0');
        $own = Website::findOrFail($answer['previewWebsiteId'])->gitSource;
        $this->assertSame(['https://github.com/acme-example/api.git', $this->installation->id, self::REPOSITORY_ID, 'acme-example/api', 'feature/invoice-csv', 'manual'],
            [$own->repository, $own->github_installation_id, $own->github_repository_id, $own->github_repository, $own->branch, $own->trigger]);
        Queue::assertPushed(ReportPreviewComment::class, fn (ReportPreviewComment $job) => $job->state === ReportPreviewComment::MAKING);
    }
}
