<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\TeamRole;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\GitHubApp as GitHubAppRecord;
use App\Models\GitHubInstallation;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\GitHub;
use Tests\TestCase;

/**
 * The GitHub accounts of the customers (GitHubInstallationController). The panel keeps an
 * installation only when the GitHub user who connected it controls the account of the
 * installation, and one installation belongs to one customer.
 */
class GitHubInstallationTest extends TestCase
{
    use GitHub;

    private const USER_TOKEN = 'ghu_UserTokenOfTheConnection000000001';

    private GitHubAppRecord $githubApp;

    private Customer $acme;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->githubApp = $this->githubApp();
        $this->acme = $this->customer();
        $this->owner = $this->actingWith($this->user(Role::Owner, $this->acme));
    }

    /** Starts a connection as the signed-in user, and gives the state. */
    private function connect(array $body = []): string
    {
        $url = $this->postJson('/api/v1/github/installations/connect', $body)->assertOk()->json('url');
        $this->assertStringStartsWith('https://github.com/apps/cloudfactory-test/installations/new?state=', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query['state'];
    }

    /**
     * Fakes the user authorisation of GitHub: the code gives a user token, and the user can
     * access the installations in the list. By default, the GitHub user is the account
     * acme-example, and has admin access to the two repositories of the installation.
     *
     * @param  list<array<string, mixed>>  $installations
     */
    private function fakeUser(array $installations, array $more = []): void
    {
        $this->fakeGitHub($more + [
            'https://github.com/login/oauth/access_token' => Http::response(['access_token' => self::USER_TOKEN, 'token_type' => 'bearer', 'scope' => '']),
            'https://api.github.com/user/installations/*/repositories*' => Http::response(self::userRepositories([true, true])),
            'https://api.github.com/user/installations*' => Http::response(['total_count' => count($installations), 'installations' => $installations]),
            'https://api.github.com/user' => Http::response(['id' => self::ACCOUNT_ID, 'login' => 'acme-example', 'type' => 'User']),
            'https://api.github.com/applications/*/token' => Http::response('', 204),
        ]);
    }

    /**
     * An answer of GET /user/installations/{id}/repositories: the repositories of the
     * installation that the user can access, with "admin" for each one.
     *
     * @param  list<bool>  $admin
     */
    private static function userRepositories(array $admin): array
    {
        $repositories = array_map(fn (int $i) => self::repositoryAnswer(['id' => self::REPOSITORY_ID + $i, 'full_name' => 'acme-example/repo-'.$i,
            'permissions' => ['admin' => $admin[$i], 'maintain' => $admin[$i], 'push' => true, 'triage' => true, 'pull' => true]]), array_keys($admin));

        return ['total_count' => count($repositories), 'repositories' => $repositories];
    }

    /** An entry of GET /user/installations. */
    private static function entry(array $more = []): array
    {
        return array_replace_recursive([
            'id' => self::INSTALLATION, 'app_id' => self::APP_ID, 'app_slug' => 'cloudfactory-test', 'target_type' => 'Organization',
            'account' => ['id' => self::ACCOUNT_ID, 'login' => 'acme-example', 'type' => 'Organization'],
            'repository_selection' => 'selected', 'suspended_at' => null,
        ], $more);
    }

    private function installCallback(string $state, array $more = [])
    {
        return $this->postJson('/api/v1/github/installations/callback', $more + ['state' => $state, 'installationId' => self::INSTALLATION, 'setupAction' => 'install', 'code' => 'user-code-1']);
    }

    public function test_a_customer_starts_a_connection_with_a_state_for_the_user_and_the_customer(): void
    {
        $state = $this->connect();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{43}$/', $state);
        $this->assertSame(['user' => $this->owner->id, 'customer' => $this->acme->id], Cache::get('github:state:install:'.hash('sha256', $state)));
        $this->assertNotSame($state, $this->connect());

        // An administrator and a reseller select a customer that they control.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        $this->postJson('/api/v1/github/installations/connect')->assertJsonValidationErrors(['customerId' => 'Select a customer that you control.']);
        $this->connect(['customerId' => $this->acme->id]);
        $reseller = $this->customer(attributes: ['name' => 'Northwind', 'email' => 'ops@northwind.example', 'role' => 'reseller']);
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Reseller, $reseller));
        $this->postJson('/api/v1/github/installations/connect', ['customerId' => $this->acme->id])->assertJsonValidationErrors('customerId');
        $this->acme->update(['reseller_id' => $reseller->id]);
        $this->connect(['customerId' => $this->acme->id]);
    }

    public function test_the_setup_callback_keeps_an_installation_of_an_organisation_admin(): void
    {
        $state = $this->connect();
        $this->fakeUser([self::entry(['id' => 55599999, 'account' => ['id' => 1, 'login' => 'other']]), self::entry()]);
        $answer = $this->installCallback($state)->assertCreated()
            ->assertJsonPath('installationId', self::INSTALLATION)->assertJsonPath('account', 'acme-example')->assertJsonPath('accountType', 'Organization')
            ->assertJsonPath('customerId', $this->acme->id)->assertJsonPath('state', 'active')->assertJsonPath('websites', 0)
            ->assertJsonPath('settingsUrl', 'https://github.com/organizations/acme-example/settings/installations/55500001')->getContent();
        $row = GitHubInstallation::sole();
        $this->assertSame([$this->githubApp->id, $this->acme->id, self::ACCOUNT_ID, $this->owner->id], [$row->github_app_id, $row->customer_id, $row->account_id, $row->connected_by]);
        $this->assertSame(1, AuditEntry::where('action', 'Connected GitHub account')->where('target', 'acme-example')->where('customer_id', $this->acme->id)->count());

        // The code goes to github.com with the client secret, and the user token reads the list.
        Http::assertSent(fn (Request $r) => $r->url() === 'https://github.com/login/oauth/access_token' && $r['code'] === 'user-code-1'
            && $r['client_id'] === self::CLIENT_ID && $r['client_secret'] === self::CLIENT_SECRET && $r['redirect_uri'] === 'https://'.config('cloudfactory.panel_domain').'/github/connected');
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.github.com/user/installations?') && $r->header('Authorization')[0] === 'Bearer '.self::USER_TOKEN);
        // The user has admin access to each repository of the installation: the list of the user
        // has as many repositories as the installation.
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.github.com/user/installations/55500001/repositories?') && $r->header('Authorization')[0] === 'Bearer '.self::USER_TOKEN);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.github.com/installation/repositories?') && $r->header('Authorization')[0] === 'Bearer '.$this->issuedTokens[0]);
        $this->assertSame(1, $this->tokenRequests());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/access_tokens') && $r->data() === ['permissions' => ['metadata' => 'read']]);
        Http::assertNotSent(fn (Request $r) => $r->url() === 'https://api.github.com/user');
        // The panel revokes the user token.
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r->url() === 'https://api.github.com/applications/'.self::CLIENT_ID.'/token'
            && $r['access_token'] === self::USER_TOKEN && $r->header('Authorization')[0] === 'Basic '.base64_encode(self::CLIENT_ID.':'.self::CLIENT_SECRET));
        // The panel does not keep the user token.
        $this->assertStringNotContainsString(self::USER_TOKEN, $answer);
        $this->assertStringNotContainsString(self::USER_TOKEN, serialize((fn () => $this->storage)->call(Cache::getStore())));
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            $this->assertStringNotContainsString(self::USER_TOKEN, json_encode(DB::table($table)->get()), "The table {$table} has the user token.");
        }
    }

    public function test_a_member_of_the_organisation_with_no_admin_access_is_refused(): void
    {
        // The user has write access to one repository, and admin access to the other.
        $state = $this->connect();
        $this->fakeUser([self::entry()], ['https://api.github.com/user/installations/*/repositories*' => Http::response(self::userRepositories([true, false]))]);
        $this->installCallback($state)->assertForbidden()
            ->assertJsonPath('message', 'Your GitHub user does not control this GitHub account. Sign in to GitHub as the user of the account, or as a user with admin access to each repository of the app.');
        $this->assertSame(0, GitHubInstallation::count());
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/token'));
    }

    public function test_a_collaborator_on_some_repositories_of_the_organisation_is_refused(): void
    {
        // An outside collaborator with admin access to only one of the two repositories of the
        // installation: GitHub lists the installation for the user all the same.
        $state = $this->connect();
        $this->fakeUser([self::entry(['repository_selection' => 'all'])], ['https://api.github.com/user/installations/*/repositories*' => Http::response(self::userRepositories([true]))]);
        $this->installCallback($state)->assertForbidden()
            ->assertJsonPath('message', 'Your GitHub user does not control this GitHub account. Sign in to GitHub as the user of the account, or as a user with admin access to each repository of the app.');
        $this->assertSame(0, GitHubInstallation::count());
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/token'));
        // The panel does not keep the token that counted the repositories of the installation.
        $this->assertSame(1, $this->tokenRequests());
        $this->assertNull(Cache::get('github:tokens:'.self::INSTALLATION));

        // An installation that the panel cannot verify, because it has too many repositories.
        $this->resetHttp();
        $this->fakeUser([self::entry()], ['https://api.github.com/installation/repositories*' => Http::response(['total_count' => 1001, 'repositories' => [self::repositoryAnswer()]])]);
        $this->installCallback($this->connect())->assertForbidden()
            ->assertJsonPath('message', 'The panel can verify at most 1000 repositories of an organisation. Give the app access to fewer repositories on GitHub.');
        $this->assertSame(0, GitHubInstallation::count());
    }

    public function test_a_user_account_must_be_the_github_user_of_the_code(): void
    {
        $user = self::entry(['target_type' => 'User', 'account' => ['type' => 'User']]);
        // A collaborator on a repository of the account acme-example.
        $state = $this->connect();
        $this->fakeUser([$user], ['https://api.github.com/user' => Http::response(['id' => 7300999, 'login' => 'mallory', 'type' => 'User'])]);
        $this->installCallback($state)->assertForbidden()
            ->assertJsonPath('message', 'Your GitHub user does not control this GitHub account. Sign in to GitHub as the user of the account, or as a user with admin access to each repository of the app.');
        $this->assertSame(0, GitHubInstallation::count());
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/user' && $r->header('Authorization')[0] === 'Bearer '.self::USER_TOKEN);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/token'));

        // The GitHub user of the account.
        $this->resetHttp();
        $this->fakeUser([$user]);
        $this->installCallback($this->connect())->assertCreated()->assertJsonPath('accountType', 'User')
            ->assertJsonPath('settingsUrl', 'https://github.com/settings/installations/55500001');
        $this->assertSame(0, $this->tokenRequests());
    }

    public function test_a_suspended_installation_of_an_organisation_is_not_connected(): void
    {
        $state = $this->connect();
        $this->fakeUser([self::entry(['suspended_at' => '2026-11-20T10:00:00Z'])]);
        $this->installCallback($state)->assertJsonValidationErrors(['code' => 'The GitHub App is suspended on the GitHub account acme-example. Unsuspend it on GitHub, then connect the account again.']);
        $this->assertSame(0, GitHubInstallation::count());
        $this->assertSame(0, $this->tokenRequests());
    }

    public function test_a_forged_installation_id_gives_no_repositories(): void
    {
        $state = $this->connect();
        // The user of the code cannot access the installation of the request.
        $this->fakeUser([self::entry(['id' => 55599999])]);
        $this->installCallback($state)->assertForbidden()
            ->assertJsonPath('message', 'Your GitHub user does not control this GitHub account. Sign in to GitHub as the user of the account, or as a user with admin access to each repository of the app.');
        $this->assertSame(0, GitHubInstallation::count());
        $this->assertSame(0, $this->tokenRequests());
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/token'));
        // The panel reads at most 10 pages of the list of the user.
        $state = $this->connect();
        $this->resetHttp();
        $this->fakeUser(array_map(fn (int $i) => self::entry(['id' => 60000000 + $i]), range(1, 100)));
        $this->installCallback($state)->assertForbidden();
        $this->assertSame(10, Http::recorded(fn (Request $r) => str_contains($r->url(), '/user/installations'))->count());
        $this->assertSame(0, GitHubInstallation::count());

        // A code that GitHub does not accept.
        $state = $this->connect();
        $this->resetHttp();
        $this->fakeUser([self::entry()], ['https://github.com/login/oauth/access_token' => Http::response(['error' => 'bad_verification_code'])]);
        $this->installCallback($state)->assertJsonValidationErrors(['code' => 'The code from GitHub is too old, or the panel used it already. Start again in the panel.']);
        $this->installCallback($this->connect(), ['code' => null])->assertJsonValidationErrors(['code' => 'GitHub gave no user authorisation. Speak to your provider.']);
        $this->assertSame(0, GitHubInstallation::count());
    }

    public function test_an_installation_of_a_different_app_is_refused(): void
    {
        $state = $this->connect();
        $this->fakeUser([self::entry(['app_id' => 7654321])]);
        $this->installCallback($state)->assertForbidden();
        $this->assertSame(0, GitHubInstallation::count());
    }

    public function test_the_state_is_single_use(): void
    {
        $state = $this->connect();
        $this->fakeUser([self::entry()]);
        $this->installCallback($state)->assertCreated();
        $this->installCallback($state)->assertJsonValidationErrors(['state' => 'The connection is too old, or it is not yours. Start again in the panel.']);
        $this->installCallback('a-state-that-the-panel-did-not-make')->assertJsonValidationErrors('state');
    }

    public function test_the_state_expires_after_10_minutes(): void
    {
        $state = $this->connect();
        $this->fakeUser([self::entry()]);
        $this->travel(601)->seconds();
        $this->installCallback($state)->assertJsonValidationErrors('state');
        Http::assertNothingSent();
    }

    public function test_the_state_of_a_different_user_is_refused(): void
    {
        $state = $this->connect();
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $this->fakeUser([self::entry()]);
        $this->installCallback($state)->assertJsonValidationErrors('state');
        Http::assertNothingSent();
        $this->assertSame(0, GitHubInstallation::count());
    }

    public function test_the_state_is_bound_to_the_customer(): void
    {
        $reseller = $this->customer(attributes: ['name' => 'Northwind', 'email' => 'ops@northwind.example', 'role' => 'reseller']);
        $this->acme->update(['reseller_id' => $reseller->id]);
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Reseller, $reseller));
        $state = $this->connect(['customerId' => $this->acme->id]);
        // The reseller lost the customer before GitHub sent the browser back.
        $this->acme->update(['reseller_id' => null]);
        $this->fakeUser([self::entry()]);
        $this->installCallback($state)->assertJsonValidationErrors('state');
        Http::assertNothingSent();
        $this->assertSame(0, GitHubInstallation::count());
    }

    public function test_a_suspended_customer_cannot_connect(): void
    {
        $state = $this->connect();
        $this->acme->update(['suspended' => true]);
        $this->fakeUser([self::entry()]);
        $this->installCallback($state)->assertJsonValidationErrors('state');
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        $this->postJson('/api/v1/github/installations/connect', ['customerId' => $this->acme->id])->assertStatus(409)
            ->assertJsonPath('message', 'This customer is suspended. Lift the suspension before you connect GitHub.');
        $this->assertSame(0, GitHubInstallation::count());
        Http::assertNothingSent();
    }

    public function test_an_installation_of_a_different_customer_is_refused(): void
    {
        $other = $this->customer(attributes: ['name' => 'Other Ltd', 'email' => 'it@other.example']);
        $this->githubInstallation($this->githubApp, $other);
        $state = $this->connect();
        $this->fakeUser([self::entry()]);
        $this->installCallback($state)->assertStatus(409)->assertJsonPath('message', 'This GitHub account is connected to a different customer in the panel. Remove it there first.');
        $this->assertSame([$other->id], GitHubInstallation::pluck('customer_id')->all());
    }

    public function test_a_member_with_a_list_of_websites_cannot_connect_or_remove_installations(): void
    {
        $website = $this->website($this->acme, $this->server(), $this->image());
        $installation = $this->githubInstallation($this->githubApp, $this->acme);
        $state = $this->connect();
        $member = $this->user(Role::Owner, $this->acme);
        $member->forceFill(['team_role' => TeamRole::Collaborator, 'limited_websites' => true])->save();
        $member->websites()->sync([$website->id]);
        $this->app['auth']->forgetGuards();
        $this->actingWith($member);
        Http::preventStrayRequests();
        $this->getJson('/api/v1/github/installations')->assertForbidden();
        $this->postJson('/api/v1/github/installations/connect')->assertForbidden();
        $this->installCallback($state)->assertForbidden();
        $this->deleteJson("/api/v1/github/installations/{$installation->id}")->assertForbidden();
        $this->getJson("/api/v1/github/installations/{$installation->id}/repositories")->assertForbidden();
        // The member cannot give the GitHub account to a website in the list.
        $this->putJson("/api/v1/websites/{$website->id}/deploy", ['repository' => 'acme-example/api', 'branch' => 'main', 'githubInstallationId' => $installation->id])
            ->assertForbidden()->assertJsonPath('message', 'Your access is limited to some websites of the account. Ask a manager of the account to connect GitHub.');
        $this->assertNull($website->gitSource()->first());
        $this->assertSame(1, GitHubInstallation::count());
        Http::assertNothingSent();
    }

    public function test_a_customer_does_not_see_the_installations_of_a_different_customer(): void
    {
        $other = $this->customer(attributes: ['name' => 'Other Ltd', 'email' => 'it@other.example']);
        $theirs = $this->githubInstallation($this->githubApp, $other, ['installation_id' => 55500002, 'account_login' => 'other-org']);
        $mine = $this->githubInstallation($this->githubApp, $this->acme);
        $this->getJson('/api/v1/github/installations')->assertOk()->assertJsonPath('app.slug', 'cloudfactory-test')
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->id);
        $this->getJson("/api/v1/github/installations?customerId={$other->id}")->assertOk()->assertJsonCount(0, 'data');
        // An administrator sees both, and can filter.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        $this->getJson('/api/v1/github/installations')->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/github/installations?customerId={$other->id}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $theirs->id);
    }

    public function test_a_customer_cannot_read_the_repositories_or_branches_of_a_different_customer(): void
    {
        $other = $this->customer(attributes: ['name' => 'Other Ltd', 'email' => 'it@other.example']);
        $theirs = $this->githubInstallation($this->githubApp, $other);
        $this->fakeGitHub();
        $this->getJson("/api/v1/github/installations/{$theirs->id}/repositories")->assertNotFound();
        $this->getJson("/api/v1/github/installations/{$theirs->id}/branches?repository=acme-example/api")->assertNotFound();
        $this->getJson('/api/v1/github/installations/not-an-id/repositories')->assertNotFound();
        Http::assertNothingSent();

        // The customer of the installation reads its repositories and branches.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Owner, $other));
        $this->getJson("/api/v1/github/installations/{$theirs->id}/repositories")->assertOk()->assertJsonPath('repositorySelection', 'selected')
            ->assertJsonPath('truncated', false)->assertJsonPath('data.0', ['id' => self::REPOSITORY_ID, 'fullName' => 'acme-example/api', 'private' => true, 'defaultBranch' => 'main', 'htmlUrl' => 'https://github.com/acme-example/api']);
        $this->getJson("/api/v1/github/installations/{$theirs->id}/repositories?search=STORE")->assertJsonCount(1, 'data')->assertJsonPath('data.0.fullName', 'acme-example/storefront');
        $this->getJson("/api/v1/github/installations/{$theirs->id}/branches?repository=acme-example/api")->assertOk()
            ->assertJsonPath('data', [['name' => 'main', 'protected' => true], ['name' => 'develop', 'protected' => false]])->assertJsonPath('defaultBranch', 'main');
        $this->getJson("/api/v1/github/installations/{$theirs->id}/branches?repository=other/api")->assertJsonValidationErrors('repository');
        $this->getJson("/api/v1/github/installations/{$theirs->id}/branches?repository=acme-example/secret")->assertJsonValidationErrors('repository');
        // The list uses a token that reads only the metadata, and the branches a token of the one repository.
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/access_tokens') && $r->data() === ['permissions' => ['metadata' => 'read']]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/access_tokens') && $r->data() === ['repository_ids' => [self::REPOSITORY_ID], 'permissions' => ['contents' => 'read']]);
    }

    public function test_a_customer_cannot_remove_the_installation_of_a_different_customer(): void
    {
        $other = $this->customer(attributes: ['name' => 'Other Ltd', 'email' => 'it@other.example']);
        $theirs = $this->githubInstallation($this->githubApp, $other);
        $this->deleteJson("/api/v1/github/installations/{$theirs->id}")->assertNotFound();
        $this->assertSame(1, GitHubInstallation::count());
    }

    public function test_a_request_for_the_organisation_owner_gives_requested(): void
    {
        $state = $this->connect();
        Http::preventStrayRequests();
        $this->installCallback($state, ['setupAction' => 'request', 'code' => null])->assertStatus(202)->assertJsonPath('status', 'requested')
            ->assertJsonPath('message', 'An owner of the GitHub organisation must approve the app. Then select Connect a GitHub account again, as a GitHub user with admin access to each repository of the app.');
        $this->assertSame(0, GitHubInstallation::count());
        Http::assertNothingSent();
    }

    public function test_an_installation_that_websites_use_cannot_be_removed(): void
    {
        $website = $this->website($this->acme, $this->server(), $this->image());
        $installation = $this->githubInstallation($this->githubApp, $this->acme);
        $source = $this->githubSource($website, $installation);
        $this->getJson('/api/v1/github/installations')->assertJsonPath('data.0.websites', 1);
        $this->deleteJson("/api/v1/github/installations/{$installation->id}")->assertStatus(409)
            ->assertJsonPath('message', '1 websites deploy from this GitHub account. Change their repository first.');
        $source->delete();
        $this->deleteJson("/api/v1/github/installations/{$installation->id}")->assertNoContent();
        $this->assertSame(0, GitHubInstallation::count());
        $this->assertSame(1, AuditEntry::where('action', 'Removed GitHub account')->where('customer_id', $this->acme->id)->count());
    }

    public function test_the_repository_list_is_kept_for_60_seconds(): void
    {
        $installation = $this->githubInstallation($this->githubApp, $this->acme);
        $this->fakeGitHub();
        $this->getJson("/api/v1/github/installations/{$installation->id}/repositories")->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/github/installations/{$installation->id}/repositories?search=api")->assertOk()->assertJsonCount(1, 'data');
        $list = fn () => Http::recorded(fn (Request $r) => str_contains($r->url(), '/installation/repositories'))->count();
        $this->assertSame(1, $list());
        // The cache has the list, but no token.
        $this->assertStringNotContainsString('ghs_', serialize(Cache::get('github:repositories:'.$installation->id)));
        $this->travel(61)->seconds();
        $this->getJson("/api/v1/github/installations/{$installation->id}/repositories")->assertOk();
        $this->assertSame(2, $list());

        // A suspended installation gives its text.
        $installation->update(['state' => GitHubInstallation::SUSPENDED]);
        $this->getJson("/api/v1/github/installations/{$installation->id}/repositories")->assertStatus(409)
            ->assertJsonPath('message', 'The GitHub App is suspended on the GitHub account acme-example. Unsuspend it on GitHub.');
    }

    public function test_the_list_shows_at_most_500_repositories(): void
    {
        $installation = $this->githubInstallation($this->githubApp, $this->acme);
        $this->fakeGitHub(['https://api.github.com/installation/repositories*' => function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
            $page = (int) $query['page'];

            return Http::response(['total_count' => 650, 'repositories' => array_map(fn (int $i) => self::repositoryAnswer(['id' => $page * 1000 + $i, 'full_name' => "acme-example/repo-{$page}-{$i}"]), range(1, 100))]);
        }]);
        $this->getJson("/api/v1/github/installations/{$installation->id}/repositories")->assertOk()->assertJsonCount(500, 'data')->assertJsonPath('truncated', true);
        $this->assertSame(5, Http::recorded(fn (Request $r) => str_contains($r->url(), '/installation/repositories'))->count());
    }

    public function test_connecting_again_moves_the_sources_of_a_removed_installation(): void
    {
        $website = $this->website($this->acme, $this->server(), $this->image());
        $old = $this->githubInstallation($this->githubApp, $this->acme, ['installation_id' => 55500009, 'state' => GitHubInstallation::REMOVED]);
        $source = $this->githubSource($website, $old);
        $state = $this->connect();
        $this->fakeUser([self::entry(['repository_selection' => 'all'])]);
        $new = $this->installCallback($state)->assertCreated()->assertJsonPath('websites', 1)->assertJsonPath('repositorySelection', 'all')->json('id');
        $this->assertSame($new, $source->fresh()->github_installation_id);
        $this->assertNull(GitHubInstallation::find($old->id));

        // A connection of the same installation again changes the row.
        $this->resetHttp();
        $this->fakeUser([self::entry()]);
        $this->installCallback($this->connect())->assertOk()->assertJsonPath('id', $new)->assertJsonPath('repositorySelection', 'selected');
        $this->assertSame(1, GitHubInstallation::count());
    }

    /** Removes the fakes and the recorded requests of the HTTP client. */
    private function resetHttp(): void
    {
        $this->app->forgetInstance('Illuminate\Http\Client\Factory');
        Http::clearResolvedInstances();
    }
}
