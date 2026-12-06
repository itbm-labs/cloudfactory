<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\GitHubApp as GitHubAppRecord;
use App\Models\GitHubInstallation;
use App\Models\GitSource;
use App\Models\Preview;
use App\Models\Release;
use App\Models\Website;
use App\Services\Git\GitHubApp;
use App\Services\Git\GitHubEvents;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\GitHub;
use Tests\TestCase;

/**
 * The webhook of the GitHub App (GitHubEvents): only a correct X-Hub-Signature-256 of the app
 * secret. The panel finds the Git sources by the installation and the repository, and ignores
 * the events of an installation that no customer connected.
 */
class GitHubWebhookTest extends TestCase
{
    use GitHub;

    private GitHubAppRecord $githubApp;

    private Customer $acme;

    private Website $site;

    private GitHubInstallation $installation;

    private GitSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->githubApp = $this->githubApp();
        $this->acme = $this->customer();
        $this->site = $this->website($this->acme, $this->server(), $this->image());
        $this->installation = $this->githubInstallation($this->githubApp, $this->acme);
        $this->source = $this->githubSource($this->site, $this->installation, ['trigger' => GitSource::WEBHOOK]);
        // The webhook never calls GitHub.
        Http::preventStrayRequests();
    }

    /** Sends a body with the headers as they are, with no signature that the test does not give. */
    private function raw(string $body, array $headers)
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_GITHUB_EVENT' => 'push',
            'HTTP_X_GITHUB_DELIVERY' => uniqid('d', true), 'HTTP_X_GITHUB_HOOK_INSTALLATION_TARGET_ID' => (string) self::APP_ID];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', '/api/v1/hooks/github', [], [], [], $server, $body);
    }

    public function test_a_request_with_no_signature_is_refused(): void
    {
        $this->appHook('push', self::pushEvent(), ['X-Hub-Signature-256' => null])->assertUnauthorized();
        $this->appHook('push', self::pushEvent(), ['X-Hub-Signature-256' => ''])->assertUnauthorized();
        $this->assertSame(0, Release::count());
    }

    public function test_a_request_with_a_wrong_signature_is_refused(): void
    {
        $this->appHook('push', self::pushEvent(), secret: 'a-different-secret')->assertUnauthorized()
            ->assertJsonPath('message', 'The request has no correct signature of the GitHub App.');
        // The webhook secret of the Git source is not the secret of the app.
        $this->appHook('push', self::pushEvent(), secret: $this->source->webhook_secret)->assertUnauthorized();
        $this->appHook('push', self::pushEvent(), ['X-Hub-Signature-256' => 'sha1='.hash_hmac('sha1', (string) json_encode(self::pushEvent()), self::WEBHOOK_SECRET)])->assertUnauthorized();
        $this->assertSame(0, Release::count());
    }

    public function test_a_signature_of_a_different_body_is_refused(): void
    {
        $signed = (string) json_encode(self::pushEvent(commit: str_repeat('a', 40)));
        $sent = (string) json_encode(self::pushEvent(commit: str_repeat('b', 40)));
        $this->raw($sent, ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $signed, self::WEBHOOK_SECRET)])->assertUnauthorized();
        $this->raw($signed.' ', ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $signed, self::WEBHOOK_SECRET)])->assertUnauthorized();
        $this->assertSame(0, Release::count());
    }

    public function test_only_x_hub_signature_256_is_accepted(): void
    {
        $body = (string) json_encode(self::pushEvent());
        // The headers of other Git hosts with the secret of the app.
        $this->raw($body, ['X-Hub-Signature' => 'sha1='.hash_hmac('sha1', $body, self::WEBHOOK_SECRET)])->assertUnauthorized();
        $this->raw($body, ['X-Gitea-Signature' => hash_hmac('sha256', $body, self::WEBHOOK_SECRET)])->assertUnauthorized();
        $this->raw($body, ['X-Gitlab-Token' => self::WEBHOOK_SECRET])->assertUnauthorized();
        $this->raw($body, ['X-Hub-Signature-256' => hash_hmac('sha256', $body, self::WEBHOOK_SECRET)])->assertUnauthorized();
        $this->assertSame(0, Release::count());
        $this->raw($body, ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, self::WEBHOOK_SECRET)])->assertAccepted();
        $this->assertSame(1, Release::count());
    }

    public function test_the_signature_is_compared_in_constant_time(): void
    {
        $body = (string) json_encode(self::pushEvent());
        $good = hash_hmac('sha256', $body, self::WEBHOOK_SECRET);
        $request = fn (string $signature) => HttpRequest::create('/api/v1/hooks/github', 'POST', server: ['HTTP_X_HUB_SIGNATURE_256' => $signature], content: $body);
        $this->assertTrue(GitHubEvents::verify($request('sha256='.$good), self::WEBHOOK_SECRET));
        $this->assertTrue(GitHubEvents::verify($request('SHA256='.strtoupper($good)), self::WEBHOOK_SECRET));
        $last = substr($good, -1) === '0' ? '1' : '0';
        $this->assertFalse(GitHubEvents::verify($request('sha256='.substr($good, 0, -1).$last), self::WEBHOOK_SECRET));
        $this->assertFalse(GitHubEvents::verify($request('sha256='.substr($good, 0, -1)), self::WEBHOOK_SECRET));
        $this->assertFalse(GitHubEvents::verify($request('sha256='.$good), ''));
        // The code compares the signature with hash_equals.
        $code = (string) file_get_contents(app_path('Services/Git/GitHubEvents.php'));
        $this->assertMatchesRegularExpression('/hash_equals\(hash_hmac\(\'sha256\', \$request->getContent\(\), \$secret\)/', $code);
    }

    public function test_the_webhook_gives_404_with_no_app(): void
    {
        $this->source->delete();
        $this->installation->delete();
        $this->githubApp->delete();
        $this->appHook('push', self::pushEvent())->assertNotFound()->assertJsonPath('message', 'The panel has no GitHub App.');
        $this->appHook('ping', ['zen' => 'Keep it simple.'])->assertNotFound();
    }

    public function test_a_ping_gives_ok(): void
    {
        $this->appHook('ping', ['zen' => 'Keep it simple.', 'hook_id' => 1])->assertOk()->assertJsonPath('status', 'ok')
            ->assertJsonPath('message', 'The webhook of the GitHub App operates.');
        Http::assertNothingSent();
    }

    public function test_a_push_deploys_the_sources_of_the_installation_and_branch(): void
    {
        $shop = $this->website($this->acme, $this->site->server, $this->site->image, 'shop.acme.example');
        $this->githubSource($shop, $this->installation, ['trigger' => GitSource::WEBHOOK]);
        $staging = $this->website($this->acme, $this->site->server, $this->site->image, 'staging.acme.example');
        $this->githubSource($staging, $this->installation, ['trigger' => GitSource::WEBHOOK, 'branch' => 'develop']);
        $commit = str_repeat('b', 40);

        $websites = $this->appHook('push', self::pushEvent('main', $commit))->assertAccepted()->assertJsonPath('status', 'ok')
            ->assertJsonPath('message', 'The panel read the push to main of acme-example/api.')->json('websites');
        $this->assertEqualsCanonicalizing([$this->site->id, $shop->id, $staging->id], array_column($websites, 'websiteId'));
        $status = array_column($websites, 'status', 'websiteId');
        $this->assertSame(['started', 'started', 'ignored'], [$status[$this->site->id], $status[$shop->id], $status[$staging->id]]);
        foreach ([$this->site, $shop] as $website) {
            $release = Release::where('website_id', $website->id)->sole();
            $this->assertSame([GitSource::WEBHOOK, $commit, 'main'], [$release->trigger, $release->commit, $release->ref]);
        }
        $this->assertSame(0, Release::where('website_id', $staging->id)->count());
        $this->assertSame(2, AuditEntry::where('action', 'Started deploy from webhook')->where('customer_id', $this->acme->id)->count());

        // A push during the deploys: the panel deploys it after them.
        $this->appHook('push', self::pushEvent('main', str_repeat('c', 40)))->assertAccepted()->assertJsonPath('websites.0.status', 'queued');
        $this->assertTrue($this->source->fresh()->deploy_queued);
        // A tag or a removed branch: no deploy.
        $this->appHook('push', self::pushEvent(more: ['ref' => 'refs/tags/v1.0']))->assertOk();
        $this->appHook('push', self::pushEvent('develop', str_repeat('0', 40), ['deleted' => true]))->assertOk();
        $this->assertSame(2, Release::count());
        Http::assertNothingSent();
    }

    public function test_a_push_does_not_deploy_a_source_of_a_different_installation_with_the_same_repository_name(): void
    {
        $globex = $this->customer(attributes: ['name' => 'Globex', 'email' => 'it@globex.example']);
        $other = $this->githubInstallation($this->githubApp, $globex, ['installation_id' => 55500002, 'account_id' => self::ACCOUNT_ID]);
        $site = $this->website($globex, $this->site->server, $this->site->image, 'globex.example');
        $this->githubSource($site, $other, ['trigger' => GitSource::WEBHOOK]);

        $this->appHook('push', self::pushEvent())->assertAccepted()->assertJsonCount(1, 'websites')->assertJsonPath('websites.0.websiteId', $this->site->id);
        $this->assertSame(0, Release::where('website_id', $site->id)->count());
        $this->appHook('push', self::pushEvent(more: ['installation' => ['id' => 55500002]]))->assertAccepted()->assertJsonCount(1, 'websites')->assertJsonPath('websites.0.websiteId', $site->id);
        $this->assertSame([1, 1], [Release::where('website_id', $this->site->id)->count(), Release::where('website_id', $site->id)->count()]);
    }

    public function test_a_push_does_not_deploy_a_website_that_moved_to_a_different_customer(): void
    {
        $globex = $this->customer(attributes: ['name' => 'Globex', 'email' => 'it@globex.example']);
        $this->site->update(['customer_id' => $globex->id]);
        $this->appHook('push', self::pushEvent())->assertOk()
            ->assertJsonPath('status', 'ignored')->assertJsonPath('message', 'No website deploys from this repository.');
        $this->assertSame(0, Release::count());
    }

    public function test_a_push_with_a_different_repository_id_is_ignored(): void
    {
        // A user removed the repository and made a new one with the same name.
        $this->appHook('push', self::pushEvent(more: ['repository' => ['id' => 810000099]]))->assertOk()
            ->assertJsonPath('status', 'ignored')->assertJsonPath('message', 'No website deploys from this repository.');
        $this->appHook('push', self::pushEvent(more: ['repository' => ['full_name' => 'acme-example/other']]))->assertOk()->assertJsonPath('status', 'ignored');
        $this->appHook('push', self::pushEvent(more: ['repository' => ['id' => (string) self::REPOSITORY_ID]]))->assertOk()->assertJsonPath('status', 'ignored');
        $this->appHook('push', self::pushEvent(more: ['repository' => ['full_name' => '../api']]))->assertOk()->assertJsonPath('status', 'ignored');
        $this->assertSame(0, Release::count());
        // The name is the same with other capital letters: the website deploys.
        $this->appHook('push', self::pushEvent(more: ['repository' => ['full_name' => 'Acme-Example/API']]))->assertAccepted();
        $this->assertSame(1, Release::count());
    }

    public function test_a_push_to_a_different_branch_or_with_the_trigger_manual_is_ignored(): void
    {
        $this->appHook('push', self::pushEvent('develop'))->assertOk()->assertJsonPath('websites.0.status', 'ignored')
            ->assertJsonPath('websites.0.message', 'The deploys of this website use the branch main.');
        $this->source->update(['trigger' => GitSource::MANUAL]);
        $this->appHook('push', self::pushEvent())->assertOk()->assertJsonPath('websites.0.status', 'ignored')
            ->assertJsonPath('websites.0.message', 'The deploys of this website do not start with the webhook.');
        $this->source->update(['trigger' => GitSource::SCHEDULE]);
        $this->appHook('push', self::pushEvent())->assertOk()->assertJsonPath('websites.0.status', 'ignored');
        $this->assertSame(0, Release::count());
    }

    public function test_an_event_of_an_installation_that_no_customer_has_is_ignored(): void
    {
        $this->appHook('push', self::pushEvent(more: ['installation' => ['id' => 55599999]]))->assertOk()
            ->assertJsonPath('status', 'ignored')->assertJsonPath('message', 'No customer of the panel connected this GitHub account.');
        $this->appHook('installation', ['action' => 'created', 'installation' => ['id' => 55599999, 'account' => ['id' => 1, 'login' => 'mallory', 'type' => 'User'], 'repository_selection' => 'all']])
            ->assertOk()->assertJsonPath('status', 'ignored');
        $this->appHook('push', self::pushEvent(more: ['installation' => ['id' => (string) self::INSTALLATION]]))->assertOk()->assertJsonPath('status', 'ignored');
        $this->appHook('push', array_diff_key(self::pushEvent(), ['installation' => true]))->assertOk()->assertJsonPath('status', 'ignored');
        // An installation of the same number for a different app of the panel: none, because
        // the panel has one app. A row of a different app is not found.
        $this->assertSame(1, GitHubInstallation::count());
        $this->assertSame(0, Release::count());
    }

    public function test_a_repeated_delivery_is_ignored(): void
    {
        $delivery = '72d3162e-cc78-11e3-81ab-4c9367dc0958';
        $this->appHook('push', self::pushEvent(), ['X-GitHub-Delivery' => $delivery])->assertAccepted();
        $this->appHook('push', self::pushEvent(), ['X-GitHub-Delivery' => $delivery])->assertOk()->assertJsonPath('status', 'ignored')
            ->assertJsonPath('message', 'The panel has this delivery already.');
        $this->appHook('push', self::pushEvent(), ['X-GitHub-Delivery' => null])->assertOk()->assertJsonPath('message', 'The request has no delivery ID.');
        $this->assertSame(1, Release::count());
        // A delivery with a wrong signature does not use the ID.
        $this->appHook('push', self::pushEvent(), ['X-GitHub-Delivery' => 'new-delivery'], 'wrong')->assertUnauthorized();
        $this->assertFalse(Cache::has('github:delivery:'.hash('sha256', 'new-delivery')));
    }

    public function test_a_redelivery_after_a_server_error_is_handled(): void
    {
        $delivery = '72d3162e-cc78-11e3-81ab-4c9367dc0958';
        $key = 'github:delivery:'.hash('sha256', $delivery);
        // The database refuses the deploy, for example because of a deadlock.
        Release::creating(fn () => throw new \RuntimeException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found'));
        $this->appHook('push', self::pushEvent(), ['X-GitHub-Delivery' => $delivery])->assertServerError();
        $this->assertFalse(Cache::has($key));
        $this->assertSame(0, Release::count());

        // The administrator selects "Redeliver" on GitHub: the same delivery ID deploys the push.
        Release::flushEventListeners();
        $this->appHook('push', self::pushEvent(), ['X-GitHub-Delivery' => $delivery])->assertAccepted();
        $this->assertTrue(Cache::has($key));
        $this->assertSame(1, Release::count());
        $this->appHook('push', self::pushEvent(), ['X-GitHub-Delivery' => $delivery])->assertOk()->assertJsonPath('message', 'The panel has this delivery already.');
        $this->assertSame(1, Release::count());
    }

    /** A pull request event of the app for acme-example/api. */
    private static function pullRequest(string $action, array $more = []): array
    {
        return array_replace_recursive([
            'action' => $action, 'number' => 12,
            'pull_request' => [
                'number' => 12, 'title' => 'Add the CSV export', 'html_url' => 'https://github.com/acme-example/api/pull/12',
                'head' => ['ref' => 'feature/invoice-csv', 'sha' => str_repeat('e', 40), 'repo' => ['full_name' => 'acme-example/api']],
                'base' => ['ref' => 'main', 'repo' => ['full_name' => 'acme-example/api']],
            ],
            'repository' => ['id' => self::REPOSITORY_ID, 'full_name' => 'acme-example/api'],
            'installation' => ['id' => self::INSTALLATION],
        ], $more);
    }

    public function test_a_pull_request_makes_the_preview(): void
    {
        $this->appHook('pull_request', self::pullRequest('opened'))->assertOk()->assertJsonPath('status', 'ignored')
            ->assertJsonPath('message', 'No website with previews deploys from this repository.');
        $this->source->update(['previews' => true, 'preview_domain' => 'preview.acme.example', 'preview_limit' => 3]);
        $answer = $this->appHook('pull_request', self::pullRequest('opened'))->assertAccepted()->assertJsonPath('websites.0.websiteId', $this->site->id)
            ->assertJsonPath('websites.0.status', 'started')->json('websites.0');
        $preview = Preview::sole();
        $this->assertSame([$answer['previewWebsiteId'], 12, 'feature/invoice-csv'], [$preview->preview_website_id, $preview->number, $preview->branch]);
        $this->assertSame('pr-12.preview.acme.example', Website::findOrFail($answer['previewWebsiteId'])->name);
        $this->appHook('pull_request', self::pullRequest('closed'))->assertAccepted()->assertJsonPath('websites.0.status', 'removing');
        Http::assertNothingSent();
    }

    public function test_a_pull_request_from_a_fork_is_ignored(): void
    {
        $this->source->update(['previews' => true, 'preview_domain' => 'preview.acme.example', 'preview_limit' => 3]);
        $this->appHook('pull_request', self::pullRequest('opened', ['pull_request' => ['head' => ['repo' => ['full_name' => 'mallory/api']]]]))->assertOk()
            ->assertJsonPath('websites.0.status', 'ignored');
        $this->appHook('pull_request', self::pullRequest('opened', ['pull_request' => ['head' => ['repo' => null]]]))->assertOk()->assertJsonPath('websites.0.status', 'ignored');
        $this->assertSame(0, Preview::count());
    }

    public function test_installation_deleted_turns_off_the_installation(): void
    {
        // A kept token and a kept repository list of the installation.
        $this->fakeGitHub();
        app(GitHubApp::class)->repositories($this->installation);
        $this->assertNotNull(Cache::get('github:tokens:'.self::INSTALLATION));
        $this->assertNotNull(Cache::get('github:repositories:'.$this->installation->id));

        $this->appHook('installation', ['action' => 'deleted', 'installation' => ['id' => self::INSTALLATION, 'account' => ['id' => self::ACCOUNT_ID, 'login' => 'acme-example', 'type' => 'Organization']]])
            ->assertOk()->assertJsonPath('message', 'The panel turned off the GitHub account acme-example.');
        $this->assertSame(GitHubInstallation::REMOVED, $this->installation->fresh()->state);
        $this->assertNull(Cache::get('github:tokens:'.self::INSTALLATION));
        $this->assertNull(Cache::get('github:repositories:'.$this->installation->id));
        $this->assertSame(1, AuditEntry::where('action', 'GitHub App removed from account')->where('customer_id', $this->acme->id)->count());
        // The row stays: the websites show the state, and connecting again moves them.
        $this->assertSame($this->installation->id, $this->source->fresh()->github_installation_id);
        $this->appHook('push', self::pushEvent())->assertOk()->assertJsonPath('status', 'ignored')
            ->assertJsonPath('message', 'The GitHub App is not installed on the GitHub account acme-example now. Connect the account again.');
        $this->assertSame(0, Release::count());
    }

    public function test_installation_suspend_and_unsuspend(): void
    {
        $event = fn (string $action) => ['action' => $action, 'installation' => ['id' => self::INSTALLATION, 'account' => ['id' => self::ACCOUNT_ID, 'login' => 'acme-example', 'type' => 'Organization']]];
        $this->appHook('installation', $event('suspend'))->assertOk();
        $this->assertSame(GitHubInstallation::SUSPENDED, $this->installation->fresh()->state);
        $this->appHook('push', self::pushEvent())->assertOk()->assertJsonPath('status', 'ignored');
        $this->assertSame(0, Release::count());
        $this->appHook('installation', $event('unsuspend'))->assertOk();
        $this->assertSame(GitHubInstallation::ACTIVE, $this->installation->fresh()->state);
        $this->appHook('push', self::pushEvent())->assertAccepted();
        $this->assertSame(1, Release::count());
        $this->assertSame([1, 1], [AuditEntry::where('action', 'GitHub App suspended on account')->count(), AuditEntry::where('action', 'GitHub App unsuspended on account')->count()]);

        // A removed installation stays removed after "unsuspend".
        $this->installation->update(['state' => GitHubInstallation::REMOVED]);
        $this->appHook('installation', $event('unsuspend'))->assertOk();
        $this->assertSame(GitHubInstallation::REMOVED, $this->installation->fresh()->state);
        // An event does not change the account to a different account.
        $this->installation->update(['state' => GitHubInstallation::ACTIVE]);
        $this->appHook('installation', ['action' => 'new_permissions_accepted', 'installation' => ['id' => self::INSTALLATION, 'repository_selection' => 'all',
            'account' => ['id' => 999, 'login' => 'mallory', 'type' => 'User']]])->assertOk();
        $this->assertSame(['acme-example', 'all'], [$this->installation->fresh()->account_login, $this->installation->fresh()->repository_selection]);
    }

    public function test_installation_repositories_forgets_the_repository_list(): void
    {
        $this->fakeGitHub();
        app(GitHubApp::class)->repositories($this->installation);
        $this->assertNotNull(Cache::get('github:repositories:'.$this->installation->id));
        $this->appHook('installation_repositories', [
            'action' => 'removed', 'installation' => ['id' => self::INSTALLATION, 'repository_selection' => 'selected'],
            'repositories_removed' => [['id' => self::REPOSITORY_ID, 'full_name' => 'acme-example/api']], 'repositories_added' => [],
        ])->assertOk();
        $this->assertNull(Cache::get('github:repositories:'.$this->installation->id));
        $this->assertNull(Cache::get('github:tokens:'.self::INSTALLATION));
        $this->assertSame('acme-example/api: 1 websites', AuditEntry::where('action', 'GitHub repository access removed')->sole()->target);
        $this->appHook('installation_repositories', ['action' => 'added', 'installation' => ['id' => self::INSTALLATION, 'repository_selection' => 'all'], 'repositories_added' => []])->assertOk();
        $this->assertSame('all', $this->installation->fresh()->repository_selection);
    }

    public function test_an_event_for_a_different_app_is_ignored(): void
    {
        $this->appHook('push', self::pushEvent(), ['X-GitHub-Hook-Installation-Target-ID' => '7654321'])->assertOk()
            ->assertJsonPath('status', 'ignored')->assertJsonPath('message', 'The event is for a different GitHub App.');
        $this->appHook('push', self::pushEvent(), ['X-GitHub-Hook-Installation-Target-ID' => null])->assertOk()->assertJsonPath('status', 'ignored');
        $this->appHook('installation', ['action' => 'deleted', 'installation' => ['id' => self::INSTALLATION]], ['X-GitHub-Hook-Installation-Target-ID' => '7654321'])->assertOk();
        $this->assertSame(GitHubInstallation::ACTIVE, $this->installation->fresh()->state);
        $this->assertSame(0, Release::count());
    }
}
