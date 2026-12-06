<?php

namespace Tests\Support;

use App\Http\Controllers\Api\GitHubAppController;
use App\Models\Customer;
use App\Models\GitHubApp as GitHubAppRecord;
use App\Models\GitHubInstallation;
use App\Models\GitSource;
use App\Models\Website;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Helpers for the tests of the GitHub App (docs/github-app.md). The tests never call GitHub:
 * Http::fake answers for api.github.com and github.com, and each other request fails.
 */
trait GitHub
{
    protected const APP_ID = 1234567;

    protected const CLIENT_ID = 'Iv23liTEST0000000000';

    protected const CLIENT_SECRET = 'test-client-secret-5f1c9a7e2b';

    protected const WEBHOOK_SECRET = 'test-webhook-secret-8d3e6b0a4c';

    protected const INSTALLATION = 55500001;

    protected const ACCOUNT_ID = 7300001;

    protected const REPOSITORY_ID = 810000001;

    /** The ID of a new GitHub deployment in the fake answers. */
    protected const DEPLOYMENT_ID = 700001;

    /** The head of the branch "main" of acme-example/api in the fake answers. */
    protected const HEAD = 'cccccccccccccccccccccccccccccccccccccccc';

    /** @var list<string> the tokens that the fake GitHub gave */
    protected array $issuedTokens = [];

    private static ?string $githubKey = null;

    /** An RSA key of 2048 bits for the tests, made once. */
    protected static function githubKey(): string
    {
        if (self::$githubKey === null) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            openssl_pkey_export($key, $pem);
            self::$githubKey = $pem;
        }

        return self::$githubKey;
    }

    protected function githubApp(array $attributes = []): GitHubAppRecord
    {
        return GitHubAppRecord::create($attributes + [
            'app_id' => self::APP_ID, 'slug' => 'cloudfactory-test', 'name' => 'Cloudfactory Test', 'owner_login' => 'cloudfactory-test',
            'owner_type' => 'Organization', 'html_url' => 'https://github.com/apps/cloudfactory-test', 'client_id' => self::CLIENT_ID,
            'client_secret' => self::CLIENT_SECRET, 'private_key' => self::githubKey(), 'webhook_secret' => self::WEBHOOK_SECRET,
            'permissions' => GitHubAppController::PERMISSIONS, 'events' => GitHubAppController::EVENTS,
        ]);
    }

    protected function githubInstallation(GitHubAppRecord $app, Customer $customer, array $attributes = []): GitHubInstallation
    {
        return GitHubInstallation::create($attributes + [
            'github_app_id' => $app->id, 'customer_id' => $customer->id, 'installation_id' => self::INSTALLATION, 'account_id' => self::ACCOUNT_ID,
            'account_login' => 'acme-example', 'account_type' => 'Organization', 'repository_selection' => 'selected', 'state' => GitHubInstallation::ACTIVE,
        ]);
    }

    /** A Git source of the website that deploys acme-example/api with the installation. */
    protected function githubSource(Website $website, GitHubInstallation $installation, array $attributes = []): GitSource
    {
        return $website->gitSource()->create($attributes + [
            'repository' => 'https://github.com/acme-example/api.git', 'github_installation_id' => $installation->id,
            'github_repository_id' => self::REPOSITORY_ID, 'github_repository' => 'acme-example/api', 'branch' => 'main',
            'build_commands' => [], 'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITest test', 'private_key' => 'unused-private-key', 'secrets' => [],
        ] + GitSource::newWebhook());
    }

    /**
     * Fakes GitHub. The answers in $more come first. A token has the permissions and the
     * repositories of the request, and "metadata: read", as GitHub gives them. No other
     * request leaves the test.
     */
    protected function fakeGitHub(array $more = []): void
    {
        Http::preventStrayRequests();
        Http::fake($more + [
            'https://api.github.com/app/installations/*/access_tokens' => fn (Request $r) => Http::response($this->tokenAnswer($r), 201),
            'https://api.github.com/installation/repositories*' => Http::response(['total_count' => 2, 'repository_selection' => 'selected', 'repositories' => [
                self::repositoryAnswer(), self::repositoryAnswer(['id' => 810000002, 'full_name' => 'acme-example/storefront', 'private' => false]),
            ]]),
            'https://api.github.com/repos/acme-example/api/branches/*' => Http::response(['name' => 'main', 'commit' => ['sha' => self::HEAD]]),
            'https://api.github.com/repos/acme-example/api/branches*' => Http::response([['name' => 'main', 'protected' => true], ['name' => 'develop', 'protected' => false]]),
            'https://api.github.com/repos/acme-example/api/statuses/*' => Http::response(['id' => 1, 'state' => 'pending'], 201),
            'https://api.github.com/repos/acme-example/api/deployments/*/statuses' => Http::response(['id' => 1], 201),
            'https://api.github.com/repos/acme-example/api/deployments' => Http::response(['id' => self::DEPLOYMENT_ID], 201),
            'https://api.github.com/repos/acme-example/api/issues/comments/*' => Http::response(['id' => 900001], 200),
            'https://api.github.com/repos/acme-example/api/issues/*' => Http::response(['id' => 900001], 201),
            'https://api.github.com/repos/acme-example/api' => Http::response(self::repositoryAnswer()),
        ]);
    }

    /** @return array<string, mixed> the answer of GitHub for a new installation token */
    protected function tokenAnswer(Request $request): array
    {
        $token = 'ghs_'.str_pad((string) (count($this->issuedTokens) + 1), 36, 'T', STR_PAD_LEFT);
        $this->issuedTokens[] = $token;

        return [
            'token' => $token,
            'expires_at' => now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => ((array) ($request['permissions'] ?? [])) + ['metadata' => 'read'],
            'repository_selection' => 'selected',
            'repositories' => array_map(fn ($id) => ['id' => $id, 'full_name' => 'acme-example/api'], (array) ($request['repository_ids'] ?? [])),
        ];
    }

    /** @return array<string, mixed> a repository in an answer of GitHub */
    protected static function repositoryAnswer(array $more = []): array
    {
        return $more + [
            'id' => self::REPOSITORY_ID, 'full_name' => 'acme-example/api', 'private' => true, 'default_branch' => 'main',
            'html_url' => 'https://github.com/acme-example/api', 'owner' => ['id' => self::ACCOUNT_ID, 'login' => 'acme-example', 'type' => 'Organization'],
        ];
    }

    /** The requests to GitHub that ask for a new installation token. */
    protected function tokenRequests(): int
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/access_tokens'))->count();
    }

    /** An event of the GitHub App, with the signature of the webhook secret of the app. */
    protected function appHook(string $event, array $payload, array $headers = [], ?string $secret = null): TestResponse
    {
        $json = (string) json_encode($payload);
        $server = [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_GITHUB_EVENT' => $event,
            'HTTP_X_GITHUB_DELIVERY' => (string) Str::uuid(), 'HTTP_X_GITHUB_HOOK_INSTALLATION_TARGET_ID' => (string) self::APP_ID,
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $json, $secret ?? self::WEBHOOK_SECRET),
        ];
        foreach ($headers as $name => $value) {
            $key = 'HTTP_'.strtoupper(str_replace('-', '_', $name));
            if ($value === null) {
                unset($server[$key]);
            } else {
                $server[$key] = $value;
            }
        }
        $this->app['auth']->forgetGuards();

        return $this->call('POST', '/api/v1/hooks/github', [], [], [], $server, $json);
    }

    /** A push event of the app for acme-example/api. */
    protected static function pushEvent(string $branch = 'main', string $commit = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', array $more = []): array
    {
        return array_replace_recursive([
            'ref' => "refs/heads/{$branch}", 'before' => str_repeat('a', 40), 'after' => $commit,
            'repository' => ['id' => self::REPOSITORY_ID, 'full_name' => 'acme-example/api'],
            'installation' => ['id' => self::INSTALLATION],
        ], $more);
    }
}
