<?php

namespace Tests\Unit;

use App\Demo\DemoGitHubApp;
use App\Jobs\ReportCommitStatus;
use App\Jobs\ReportPreviewComment;
use App\Models\GitHubInstallation;
use App\Models\GitSource;
use App\Models\Preview;
use App\Models\Release;
use App\Services\Deploys\BranchChecks;
use App\Services\Git\GitHubApp;
use App\Services\Git\GitHubException;
use App\Services\Git\GitHubFeedback;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GitHub;
use Tests\TestCase;

/** The requests of the panel to GitHub (App\Services\Git\GitHubApp). */
class GitHubAppServiceTest extends TestCase
{
    use GitHub;

    /** A website of Acme with a Git source of acme-example/api with the installation. */
    private function source(array $installation = []): GitSource
    {
        $app = $this->githubApp();
        $website = $this->website($this->customer(), $this->server(), $this->image());

        return $this->githubSource($website, $this->githubInstallation($app, $website->customer, $installation));
    }

    public function test_the_jwt_is_rs256_with_iat_60_seconds_in_the_past_and_exp_at_most_10_minutes(): void
    {
        $this->freezeSecond();
        $app = $this->githubApp();
        $jwt = (new GitHubApp)->jwt($app);
        $header = json_decode(JWT::urlsafeB64Decode(explode('.', $jwt)[0]), true);
        $this->assertSame('RS256', $header['alg']);
        $public = openssl_pkey_get_details(openssl_pkey_get_private(self::githubKey()))['key'];
        $claims = (array) JWT::decode($jwt, new Key($public, 'RS256'));
        $this->assertSame(self::CLIENT_ID, $claims['iss']);
        $this->assertSame(now()->getTimestamp() - 60, $claims['iat']);
        $this->assertLessThanOrEqual(600, $claims['exp'] - now()->getTimestamp());
        $this->assertGreaterThan(0, $claims['exp'] - now()->getTimestamp());
    }

    public function test_the_client_has_a_time_limit_and_follows_no_redirect(): void
    {
        $options = GitHubApp::http(GitHubApp::API)->getOptions();
        $this->assertSame([10, 5, false], [$options['timeout'], $options['connect_timeout'], $options['allow_redirects']]);
        $this->assertSame(10, GitHubApp::http(GitHubApp::WEB)->getOptions()['timeout']);
    }

    public function test_the_client_refuses_a_different_host(): void
    {
        $this->expectException(\LogicException::class);
        GitHubApp::http('https://evil.example');
    }

    public function test_a_redirect_is_an_error_and_the_panel_does_not_follow_it(): void
    {
        $source = $this->source();
        $this->fakeGitHub(['https://api.github.com/repos/acme-example/api/branches/*' => Http::response('', 302, ['Location' => 'https://evil.example/x'])]);
        try {
            (new GitHubApp)->branchHead($source);
            $this->fail('A redirect must fail.');
        } catch (GitHubException $e) {
            $this->assertSame('unexpected', $e->reason);
        }
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'evil.example'));
    }

    public function test_each_request_goes_to_api_github_com_or_github_com(): void
    {
        $source = $this->source();
        $this->fakeGitHub([
            'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'ghu_'.str_repeat('u', 36), 'token_type' => 'bearer']),
            'https://api.github.com/user/installations/*/repositories*' => Http::response(['total_count' => 2, 'repositories' => [
                self::repositoryAnswer(['permissions' => ['admin' => true]]), self::repositoryAnswer(['id' => 810000002, 'full_name' => 'acme-example/storefront', 'permissions' => ['admin' => true]]),
            ]]),
            'https://api.github.com/user/installations*' => Http::response(['total_count' => 1, 'installations' => [['id' => self::INSTALLATION, 'app_id' => self::APP_ID,
                'account' => ['id' => self::ACCOUNT_ID, 'login' => 'acme-example', 'type' => 'Organization'], 'repository_selection' => 'selected']]]),
            'https://api.github.com/applications/*/token' => Http::response('', 204),
        ]);
        $github = new GitHubApp;
        $github->userInstallation($source->githubInstallation->app, 'abc123', self::INSTALLATION);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.github.com/user/installations/'.self::INSTALLATION.'/repositories?'));
        $github->deployToken($source);
        $github->setCommitStatus($source, self::HEAD, 'pending', 'Deploying', 'https://panel.example/websites/1/deploys', GitHubApp::CONTEXT);
        $github->writeComment($source, 7, null, 'Preview');
        $deployment = $github->createDeployment($source, self::HEAD, 'acme.example', 'Deploying', true, false);
        $github->setDeploymentStatus($source, $deployment, 'success', 'Live', 'https://acme.example', 'https://panel.example/websites/1/deploys');
        $this->assertGreaterThanOrEqual(9, count(Http::recorded()));
        foreach (Http::recorded() as [$request]) {
            $this->assertContains(parse_url($request->url(), PHP_URL_HOST), ['api.github.com', 'github.com']);
            $this->assertSame('https', parse_url($request->url(), PHP_URL_SCHEME));
        }
    }

    public function test_a_deploy_token_is_for_one_repository_and_contents_read(): void
    {
        $source = $this->source();
        $this->fakeGitHub();
        $token = (new GitHubApp)->deployToken($source);
        $this->assertMatchesRegularExpression(GitHubApp::TOKEN, $token);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/app/installations/55500001/access_tokens' && $r->method() === 'POST'
            && $r->data() === ['repository_ids' => [self::REPOSITORY_ID], 'permissions' => ['contents' => 'read']]
            && str_starts_with($r->header('Authorization')[0], 'Bearer ey'));
    }

    public function test_the_status_comment_and_deployment_tokens_have_only_their_permission(): void
    {
        $source = $this->source();
        $this->fakeGitHub();
        $github = new GitHubApp;
        $github->setCommitStatus($source, self::HEAD, 'success', 'Live', 'https://panel.example/x', GitHubApp::CONTEXT);
        $github->writeComment($source, 7, null, 'Preview');
        $deployment = $github->createDeployment($source, self::HEAD, 'acme.example', 'Deploying', true, false);
        $github->setDeploymentStatus($source, $deployment, 'in_progress', 'Deploying', null, 'https://panel.example/x');
        $bodies = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/access_tokens'))->map(fn ($pair) => $pair[0]->data())->values()->all();
        $this->assertSame([
            ['repository_ids' => [self::REPOSITORY_ID], 'permissions' => ['statuses' => 'write']],
            ['repository_ids' => [self::REPOSITORY_ID], 'permissions' => ['pull_requests' => 'write']],
            ['repository_ids' => [self::REPOSITORY_ID], 'permissions' => ['deployments' => 'write']],
        ], $bodies);
        // Each request uses the token of its own permission. The deployment status uses the kept token.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/statuses/') && $r->header('Authorization')[0] === 'Bearer '.$this->issuedTokens[0]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/issues/7/comments') && $r->header('Authorization')[0] === 'Bearer '.$this->issuedTokens[1]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/deployments') && $r->header('Authorization')[0] === 'Bearer '.$this->issuedTokens[2]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/deployments/'.self::DEPLOYMENT_ID.'/statuses') && $r->header('Authorization')[0] === 'Bearer '.$this->issuedTokens[2]);
        $this->assertSame($this->issuedTokens[2], $github->deploymentToken($source));
        $this->assertCount(3, $this->issuedTokens);
    }

    public function test_a_token_with_more_permissions_than_asked_is_refused(): void
    {
        $source = $this->source();
        $answers = [
            ['permissions' => ['contents' => 'write', 'metadata' => 'read'], 'repositories' => [['id' => self::REPOSITORY_ID]]],
            ['permissions' => ['contents' => 'read', 'issues' => 'write'], 'repositories' => [['id' => self::REPOSITORY_ID]]],
            ['permissions' => ['contents' => 'read'], 'repositories' => [['id' => self::REPOSITORY_ID], ['id' => 810000002]]],
            ['permissions' => ['contents' => 'read']],
        ];
        Http::preventStrayRequests();
        foreach ($answers as $answer) {
            Http::fake(['https://api.github.com/*' => Http::response($answer + ['token' => 'ghs_'.str_repeat('x', 36), 'expires_at' => now()->addHour()->toIso8601ZuluString()], 201)]);
            try {
                (new GitHubApp)->deployToken($source);
                $this->fail('The panel must refuse a token with more access than it asked for.');
            } catch (GitHubException $e) {
                $this->assertSame('unexpected', $e->reason);
            }
            $this->resetHttp();
        }
    }

    public function test_a_token_with_a_final_line_break_is_refused_as_the_agent_refuses_it(): void
    {
        $token = 'ghs_'.str_repeat('a', 36);
        $this->assertMatchesRegularExpression(GitHubApp::TOKEN, $token);
        foreach (["{$token}\n", "{$token}\r\n", "\n{$token}", "{$token} "] as $value) {
            $this->assertDoesNotMatchRegularExpression(GitHubApp::TOKEN, $value);
        }
        $this->assertFalse(GitHubApp::validFullName("acme-example/api\n"));
        $this->assertDoesNotMatchRegularExpression(GitHubApp::ENVIRONMENT, "preview/pr-12\n");

        // GitHub gives a token with a line break: the panel does not send it to the agent.
        $source = $this->source();
        Http::preventStrayRequests();
        Http::fake(['https://api.github.com/*' => Http::response(['token' => "{$token}\n", 'expires_at' => now()->addHour()->toIso8601ZuluString(),
            'permissions' => ['contents' => 'read', 'metadata' => 'read'], 'repositories' => [['id' => self::REPOSITORY_ID]]], 201)]);
        try {
            (new GitHubApp)->deployToken($source);
            $this->fail('The panel must refuse a token with a line break.');
        } catch (GitHubException $e) {
            $this->assertSame('unexpected', $e->reason);
        }

        // A user token with a line break is not used either.
        $this->resetHttp();
        Http::fake([
            'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'ghu_'.str_repeat('u', 36)."\n", 'token_type' => 'bearer']),
            'https://api.github.com/*' => Http::response(['message' => 'Bad credentials'], 401),
        ]);
        try {
            (new GitHubApp)->userInstallation($source->githubInstallation->app, 'user-code-1', self::INSTALLATION);
            $this->fail('The panel must refuse a user token with a line break.');
        } catch (GitHubException $e) {
            $this->assertSame('bad_code', $e->reason);
        }
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.github.com/'));
    }

    public function test_a_token_is_kept_encrypted_until_five_minutes_before_it_stops(): void
    {
        $source = $this->source();
        $this->fakeGitHub();
        $this->freezeSecond();
        (new GitHubApp)->setCommitStatus($source, self::HEAD, 'pending', 'Queued', 'https://panel.example/x', GitHubApp::CONTEXT);
        (new GitHubApp)->setCommitStatus($source, self::HEAD, 'pending', 'Started', 'https://panel.example/x', GitHubApp::CONTEXT);
        $this->assertSame(1, $this->tokenRequests());
        $keys = Cache::get('github:tokens:'.self::INSTALLATION);
        $this->assertCount(1, $keys);
        $raw = Cache::get($keys[0]);
        $this->assertIsString($raw);
        $this->assertStringNotContainsString($this->issuedTokens[0], $raw);
        $this->assertStringNotContainsString('ghs_', $raw);

        // 4 minutes before the token stops, the panel gets a new token.
        $this->travelTo(now()->addHour()->subMinutes(4));
        (new GitHubApp)->setCommitStatus($source, self::HEAD, 'success', 'Live', 'https://panel.example/x', GitHubApp::CONTEXT);
        $this->assertSame(2, $this->tokenRequests());
    }

    public function test_a_kept_token_that_github_refuses_is_made_again(): void
    {
        $source = $this->source();
        $refused = 0;
        $this->fakeGitHub(['https://api.github.com/repos/acme-example/api/statuses/*' => function () use (&$refused) {
            return $refused++ === 1 ? Http::response(['message' => 'Bad credentials'], 401) : Http::response(['id' => 1], 201);
        }]);
        (new GitHubApp)->setCommitStatus($source, self::HEAD, 'pending', 'Queued', 'https://panel.example/x', GitHubApp::CONTEXT);
        (new GitHubApp)->setCommitStatus($source, self::HEAD, 'pending', 'Started', 'https://panel.example/x', GitHubApp::CONTEXT);
        $this->assertSame(2, $this->tokenRequests());
        $this->assertSame(3, $refused);
    }

    public function test_a_deploy_token_is_never_kept(): void
    {
        $source = $this->source();
        $this->fakeGitHub();
        $github = new GitHubApp;
        $first = $github->deployToken($source);
        $second = $github->deployToken($source);
        $this->assertNotSame($first, $second);
        $this->assertSame(2, $this->tokenRequests());
        $this->assertNull(Cache::get('github:tokens:'.self::INSTALLATION));
    }

    /** @return array<string, array{0: mixed, 1: string, 2: bool, 3: string}> */
    public static function errors(): array
    {
        return [
            'no answer' => [null, 'unavailable', true, 'GitHub did not answer. Try again in a few minutes.'],
            'server error' => [[502, [], []], 'unavailable', true, 'GitHub did not answer. Try again in a few minutes.'],
            'rate limit' => [[403, ['x-ratelimit-remaining' => '0'], ['message' => 'API rate limit exceeded']], 'rate_limit', true, 'GitHub refused the request because of its rate limit. Try again later.'],
            'secondary rate limit' => [[429, ['retry-after' => '60'], []], 'rate_limit', true, 'GitHub refused the request because of its rate limit. Try again later.'],
            'bad key' => [[401, [], ['message' => 'A JSON web token could not be decoded']], 'app_key', false, 'The GitHub App of the panel does not operate. Speak to your provider.'],
            'suspended' => [[403, [], ['message' => 'This installation has been suspended']], 'suspended', false, 'The GitHub App is suspended on the GitHub account acme-example. Unsuspend it on GitHub.'],
            'removed' => [[404, [], ['message' => 'Not Found']], 'removed', false, 'The GitHub App is not installed on the GitHub account acme-example now. Connect the account again.'],
            'no access' => [[422, [], ['message' => 'There is at least one repository that does not exist or is not accessible']], 'no_access', false, 'The GitHub App has no access to the repository acme-example/api. Give the app access to it on GitHub.'],
            'redirect' => [[301, ['Location' => 'https://api.github.com/x'], []], 'unexpected', false, 'GitHub gave an answer that the panel does not expect. Try again later.'],
            'not json' => [[201, [], 'not json'], 'unexpected', false, 'GitHub gave an answer that the panel does not expect. Try again later.'],
        ];
    }

    #[DataProvider('errors')]
    public function test_the_errors_of_github_give_the_texts_for_the_customer(?array $answer, string $reason, bool $temporary, string $text): void
    {
        $source = $this->source();
        Http::preventStrayRequests();
        Http::fake(['https://api.github.com/*' => $answer === null ? Http::failedConnection() : Http::response($answer[2], $answer[0], $answer[1])]);
        try {
            (new GitHubApp)->deployToken($source);
            $this->fail('The request must fail.');
        } catch (GitHubException $e) {
            $this->assertSame([$reason, $temporary, $text], [$e->reason, $e->temporary, $e->getMessage()]);
        }
        // The state of the installation follows the answer.
        $state = ['suspended' => GitHubInstallation::SUSPENDED, 'removed' => GitHubInstallation::REMOVED][$reason] ?? GitHubInstallation::ACTIVE;
        $this->assertSame($state, $source->githubInstallation->refresh()->state);
    }

    public function test_no_secret_is_in_an_exception_or_a_log_line(): void
    {
        $source = $this->source();
        $app = $source->githubInstallation->app;
        $secrets = [self::githubKey(), self::CLIENT_SECRET, self::WEBHOOK_SECRET, 'ghs_SECRETSECRETSECRETSECRET0001', 'ghu_'.str_repeat('u', 36), 'one-time-code-77'];
        $leak = ['token' => $secrets[3], 'pem' => $secrets[0], 'webhook_secret' => $secrets[2], 'client_secret' => $secrets[1]];
        $lines = [];
        Log::listen(function (MessageLogged $e) use (&$lines) {
            $lines[] = $e->message.' '.json_encode($e->context);
        });
        $messages = [];
        foreach ([401, 422, 500, 403, 404] as $status) {
            Http::fake(['https://api.github.com/*' => Http::response($leak + ['message' => 'refused '.$secrets[3]], $status, ['X-GitHub-Request-Id' => 'ABCD:1234'])]);
            foreach ([fn () => (new GitHubApp)->deployToken($source), fn () => (new GitHubApp)->convertManifest($secrets[5])] as $call) {
                try {
                    $call();
                } catch (GitHubException $e) {
                    $messages[] = $e->getMessage();
                }
            }
            $source->githubInstallation->update(['state' => GitHubInstallation::ACTIVE]);
            $this->resetHttp();
        }
        // The user token of a connection: GitHub refuses the list, and the panel revokes the token.
        Http::fake([
            'https://github.com/login/oauth/access_token' => Http::response(['access_token' => $secrets[4]]),
            'https://api.github.com/user/installations*' => Http::response($leak, 500),
            'https://api.github.com/applications/*' => Http::response($leak, 422),
        ]);
        try {
            (new GitHubApp)->userInstallation($app, $secrets[5], self::INSTALLATION);
        } catch (GitHubException $e) {
            $messages[] = $e->getMessage();
        }
        $jwts = Http::recorded()->map(fn ($pair) => $pair[0]->header('Authorization')[0] ?? '')->filter()->all();
        $this->assertNotEmpty($lines);
        $this->assertCount(11, $messages);
        foreach ([...$messages, ...$lines] as $text) {
            foreach ([...$secrets, ...$jwts, ...array_map(fn ($s) => substr($s, 100, 40), [self::githubKey()])] as $secret) {
                $this->assertStringNotContainsString($secret, $text);
            }
            $this->assertStringNotContainsString('eyJ', $text);
        }
        $this->assertStringContainsString('ABCD:1234', implode("\n", $lines));
    }

    public function test_the_demonstration_mode_makes_no_request_to_github(): void
    {
        $source = $this->source();
        Http::preventStrayRequests();
        Http::fake();
        config(['demo.enabled' => true]);
        $github = app(GitHubApp::class);
        $this->assertInstanceOf(DemoGitHubApp::class, $github);
        $installation = $source->githubInstallation;
        $this->assertSame('ghs_'.str_repeat('0', 36), $github->deployToken($source));
        $this->assertCount(2, $github->repositories($installation)[0]);
        $this->assertSame(self::REPOSITORY_ID, $github->repository($installation, 'acme-example/api')['id']);
        $this->assertCount(3, $github->branches($installation, self::REPOSITORY_ID, 'acme-example/api')[0]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', (string) $github->branchHead($source));
        $github->setCommitStatus($source, self::HEAD, 'pending', 'x', 'https://panel.example/x', GitHubApp::CONTEXT);
        $this->assertSame(5, $github->writeComment($source, 7, 5, 'x'));
        $this->assertSame(1, $github->createDeployment($source, self::HEAD, 'acme.example', 'x', true, false));
        $github->setDeploymentStatus($source, 1, 'success', 'x', 'https://acme.example', 'https://panel.example/x');
        // The service of the real panel also refuses each request in the demonstration mode.
        $real = new GitHubApp;
        foreach ([fn () => $github->convertManifest('abc'), fn () => $github->userInstallation($installation->app, 'abc', 1), fn () => $github->describeApp($installation->app),
            fn () => $github->installationToken($installation, [], ['metadata' => 'read']), fn () => $github->deploymentToken($source),
            fn () => $real->deployToken($source), fn () => $real->setCommitStatus($source, self::HEAD, 'pending', 'x', 'https://panel.example/x', GitHubApp::CONTEXT),
            fn () => $real->convertManifest('abc')] as $call) {
            try {
                $call();
                $this->fail('The demonstration mode must refuse the request.');
            } catch (GitHubException $e) {
                $this->assertSame('demo', $e->reason);
            }
        }
        // The feedback sends no job, and the jobs and the branch check make no request.
        $release = Release::create(['website_id' => $source->website_id, 'ref' => 'main', 'state' => Release::BUILDING, 'trigger' => 'manual', 'commit' => self::HEAD]);
        GitHubFeedback::queued($release, $source);
        Queue::assertNotPushed(ReportCommitStatus::class);
        (new ReportCommitStatus($release->id, ReportCommitStatus::QUEUED))->handle($github);
        $preview = Preview::create(['website_id' => $source->website_id, 'number' => 7, 'branch' => 'feature', 'title' => 'x']);
        (new ReportPreviewComment($preview->id, ReportPreviewComment::MAKING))->handle($github);
        $source->update(['trigger' => GitSource::SCHEDULE]);
        app(BranchChecks::class)->run();
        Http::assertNothingSent();
    }

    /** Removes the fakes and the recorded requests of the HTTP client. */
    private function resetHttp(): void
    {
        $this->app->forgetInstance('Illuminate\Http\Client\Factory');
        Http::clearResolvedInstances();
        Http::preventStrayRequests();
    }
}
