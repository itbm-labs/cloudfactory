<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\TeamRole;
use App\Models\AuditEntry;
use App\Models\GitHubApp as GitHubAppRecord;
use App\Models\GitHubInstallation;
use App\Models\GitSource;
use App\Models\Release;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\GitHub;
use Tests\TestCase;

/**
 * The GitHub App of the panel (GitHubAppController): only an administrator makes, changes or
 * removes it, with the app manifest of GitHub. The keys are encrypted and no answer has them.
 */
class GitHubAppTest extends TestCase
{
    use GitHub;

    /** The answer of GitHub to the conversion of a manifest code. */
    private function conversion(array $more = []): array
    {
        return $more + [
            'id' => self::APP_ID, 'slug' => 'cloudfactory', 'node_id' => 'A_1', 'name' => 'Cloudfactory',
            'owner' => ['login' => 'acme-hosting', 'id' => 99, 'type' => 'Organization'],
            'html_url' => 'https://github.com/apps/cloudfactory', 'client_id' => self::CLIENT_ID, 'client_secret' => self::CLIENT_SECRET,
            'webhook_secret' => self::WEBHOOK_SECRET, 'pem' => self::githubKey(),
            'permissions' => ['contents' => 'read', 'deployments' => 'write', 'metadata' => 'read', 'pull_requests' => 'write', 'statuses' => 'write'],
            'events' => ['push', 'pull_request'],
        ];
    }

    /** Starts the manifest flow as the signed-in administrator, and gives the state. */
    private function startManifest(array $body = ['name' => 'Cloudfactory']): string
    {
        $url = $this->postJson('/api/v1/github/app/manifest', $body)->assertOk()->json('url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query['state'];
    }

    public function test_only_an_administrator_can_show_make_change_or_remove_the_app(): void
    {
        $customer = $this->customer();
        $reseller = $this->customer(attributes: ['name' => 'Reseller', 'email' => 'r@reseller.example', 'role' => 'reseller']);
        $member = $this->user(Role::Owner, $customer);
        $member->forceFill(['team_role' => TeamRole::Manager])->save();
        $this->githubApp();
        Http::preventStrayRequests();
        foreach ([$this->user(Role::Owner, $customer), $this->user(Role::Reseller, $reseller), $member] as $user) {
            $this->app['auth']->forgetGuards();
            $this->actingWith($user);
            $this->getJson('/api/v1/github/app')->assertForbidden()->assertJsonPath('message', 'Only administrators can do this.');
            $this->patchJson('/api/v1/github/app', ['webhookSecret' => str_repeat('w', 30)])->assertForbidden();
            $this->deleteJson('/api/v1/github/app')->assertForbidden();
            $this->postJson('/api/v1/github/app/manifest', ['name' => 'Evil'])->assertForbidden();
            $this->postJson('/api/v1/github/app/callback', ['code' => 'abc', 'state' => 'x'])->assertForbidden();
        }
        $this->assertSame(1, GitHubAppRecord::count());
        $this->assertSame(self::WEBHOOK_SECRET, GitHubAppRecord::first()->webhook_secret);
        Http::assertNothingSent();
    }

    public function test_an_administrator_token_without_the_platform_scope_cannot_change_the_app(): void
    {
        $this->githubApp();
        $this->actingWith($this->user(), ['platform:read']);
        Http::preventStrayRequests();
        $this->getJson('/api/v1/github/app')->assertOk()->assertJsonPath('app.appId', self::APP_ID);
        $this->patchJson('/api/v1/github/app', ['webhookSecret' => str_repeat('w', 30)])->assertForbidden();
        $this->deleteJson('/api/v1/github/app')->assertForbidden();
        $this->postJson('/api/v1/github/app/manifest', ['name' => 'Cloudfactory'])->assertForbidden();
        $this->postJson('/api/v1/github/app/callback', ['code' => 'abc', 'state' => 'x'])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(), ['websites:write']);
        $this->getJson('/api/v1/github/app')->assertForbidden();
        $this->assertSame(1, GitHubAppRecord::count());
    }

    public function test_the_manifest_has_the_urls_permissions_and_events_of_the_panel(): void
    {
        config(['cloudfactory.panel_domain' => 'panel.example.com']);
        $this->actingWith($this->user());
        $answer = $this->postJson('/api/v1/github/app/manifest', ['name' => 'Cloudfactory'])->assertOk()->json();
        $this->assertMatchesRegularExpression('#^https://github\.com/settings/apps/new\?state=[A-Za-z0-9]{43}$#', $answer['url']);
        $manifest = json_decode($answer['manifest'], true);
        $this->assertSame([
            'name' => 'Cloudfactory',
            'url' => 'https://panel.example.com',
            'description' => 'Deploys repositories to websites on panel.example.com, and reports the result on GitHub.',
            'hook_attributes' => ['url' => 'https://panel.example.com/api/v1/hooks/github', 'active' => true],
            'redirect_url' => 'https://panel.example.com/settings/github',
            'callback_urls' => ['https://panel.example.com/github/connected'],
            'public' => true,
            'request_oauth_on_install' => true,
            'setup_on_update' => true,
            'default_permissions' => ['contents' => 'read', 'deployments' => 'write', 'metadata' => 'read', 'pull_requests' => 'write', 'statuses' => 'write'],
            'default_events' => ['pull_request', 'push'],
        ], $manifest);

        // An app of an organisation. The name and the organisation must be valid.
        $url = $this->postJson('/api/v1/github/app/manifest', ['name' => 'Cloudfactory', 'organization' => 'acme-hosting'])->assertOk()->json('url');
        $this->assertStringStartsWith('https://github.com/organizations/acme-hosting/settings/apps/new?state=', $url);
        $this->postJson('/api/v1/github/app/manifest', ['name' => 'Cloudfactory', 'organization' => '../evil'])->assertJsonValidationErrors('organization');
        $this->postJson('/api/v1/github/app/manifest', ['name' => str_repeat('a', 35)])->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/github/app/manifest', ['name' => '<script>'])->assertJsonValidationErrors('name');
    }

    public function test_the_manifest_callback_converts_the_code_and_keeps_the_keys_encrypted(): void
    {
        $admin = $this->actingWith($this->user());
        $state = $this->startManifest();
        Http::preventStrayRequests();
        Http::fake(['https://api.github.com/app-manifests/a1b2c3/conversions' => Http::response($this->conversion(), 201)]);
        $answer = $this->postJson('/api/v1/github/app/callback', ['code' => 'a1b2c3', 'state' => $state])->assertCreated()
            ->assertJsonPath('app.appId', self::APP_ID)->assertJsonPath('app.slug', 'cloudfactory')->assertJsonPath('app.owner', 'acme-hosting')
            ->assertJsonPath('app.installUrl', 'https://github.com/apps/cloudfactory/installations/new')
            ->assertJsonPath('app.settingsUrl', 'https://github.com/organizations/acme-hosting/settings/apps/cloudfactory')
            ->assertJsonPath('app.events', ['pull_request', 'push'])->getContent();
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === 'https://api.github.com/app-manifests/a1b2c3/conversions');
        Http::assertSentCount(1);

        $app = GitHubAppRecord::sole();
        $this->assertSame([self::githubKey(), self::CLIENT_SECRET, self::WEBHOOK_SECRET, $admin->id], [$app->private_key, $app->client_secret, $app->webhook_secret, $app->created_by]);
        $row = (array) DB::table('github_apps')->first();
        foreach (['private_key', 'client_secret', 'webhook_secret'] as $column) {
            $this->assertStringNotContainsString(substr($app->{$column}, 0, 20), $row[$column]);
            $this->assertNotSame($app->{$column}, $row[$column]);
        }
        $this->assertStringNotContainsString('PRIVATE KEY', json_encode($row));
        // No answer has a key or a secret, or a part of one.
        $shown = $answer.$this->getJson('/api/v1/github/app')->assertOk()->getContent();
        foreach ([self::CLIENT_SECRET, self::WEBHOOK_SECRET, 'PRIVATE KEY', substr(self::githubKey(), 100, 40), 'pem', 'client_secret', 'webhook_secret', 'privateKey'] as $secret) {
            $this->assertStringNotContainsString($secret, $shown);
        }
        $this->assertSame(1, AuditEntry::where('action', 'Made GitHub App')->count());
    }

    public function test_a_conversion_with_no_keys_is_refused(): void
    {
        $this->actingWith($this->user());
        Http::preventStrayRequests();
        $answers = [
            $this->conversion(['pem' => '']),
            $this->conversion(['pem' => "-----BEGIN RSA PRIVATE KEY-----\nnot a key\n-----END RSA PRIVATE KEY-----"]),
            $this->conversion(['webhook_secret' => null]),
        ];
        Http::fake(['https://api.github.com/*' => Http::sequence(array_map(fn ($a) => Http::response($a, 201), $answers))
            ->push(['message' => 'Not Found'], 404)->push([], 503)]);
        foreach ($answers as $answer) {
            $this->postJson('/api/v1/github/app/callback', ['code' => 'a1b2c3', 'state' => $this->startManifest()])->assertJsonValidationErrors(['code' => 'GitHub gave an app with no keys']);
        }
        $this->postJson('/api/v1/github/app/callback', ['code' => 'a1b2c3', 'state' => $this->startManifest()])->assertJsonValidationErrors(['code' => 'The code from GitHub is too old']);
        $this->postJson('/api/v1/github/app/callback', ['code' => 'a1b2c3', 'state' => $this->startManifest()])->assertStatus(503);
        $this->postJson('/api/v1/github/app/callback', ['code' => '../../x', 'state' => $this->startManifest()])->assertJsonValidationErrors('code');
        $this->assertSame(0, GitHubAppRecord::count());
    }

    public function test_the_manifest_state_is_single_use(): void
    {
        $this->actingWith($this->user());
        $state = $this->startManifest();
        Http::preventStrayRequests();
        Http::fake(['https://api.github.com/*' => Http::response($this->conversion(), 201)]);
        $this->postJson('/api/v1/github/app/callback', ['code' => 'a1b2c3', 'state' => $state])->assertCreated();
        GitHubAppRecord::query()->delete();
        $this->postJson('/api/v1/github/app/callback', ['code' => 'a1b2c3', 'state' => $state])
            ->assertJsonValidationErrors(['state' => 'The request is too old, or it is not yours. Start again.']);
        $this->postJson('/api/v1/github/app/callback', ['code' => 'a1b2c3', 'state' => 'made-up-state'])->assertJsonValidationErrors('state');
        Http::assertSentCount(1);
    }

    public function test_the_manifest_state_expires_after_10_minutes(): void
    {
        $this->actingWith($this->user());
        $state = $this->startManifest();
        $this->travel(10)->minutes();
        $this->travel(1)->seconds();
        Http::preventStrayRequests();
        $this->postJson('/api/v1/github/app/callback', ['code' => 'a1b2c3', 'state' => $state])->assertJsonValidationErrors('state');
        Http::assertNothingSent();
    }

    public function test_the_manifest_state_is_bound_to_the_administrator(): void
    {
        $this->actingWith($this->user());
        $state = $this->startManifest();
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        Http::preventStrayRequests();
        $this->postJson('/api/v1/github/app/callback', ['code' => 'a1b2c3', 'state' => $state])->assertJsonValidationErrors('state');
        Http::assertNothingSent();
        $this->assertSame(0, GitHubAppRecord::count());
    }

    public function test_a_manifest_state_is_random(): void
    {
        $this->actingWith($this->user());
        $first = $this->startManifest();
        $second = $this->startManifest();
        $this->assertNotSame($first, $second);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{43}$/', $first);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{43}$/', $second);
    }

    public function test_a_second_app_is_refused(): void
    {
        $this->actingWith($this->user());
        $state = $this->startManifest();
        $this->githubApp();
        Http::preventStrayRequests();
        $this->postJson('/api/v1/github/app/manifest', ['name' => 'Second'])->assertStatus(409)->assertJsonPath('message', 'The panel has a GitHub App. Remove it first.');
        $this->postJson('/api/v1/github/app/callback', ['code' => 'a1b2c3', 'state' => $state])->assertStatus(409);
        Http::assertNothingSent();
        $this->assertSame(1, GitHubAppRecord::count());
    }

    public function test_a_new_private_key_must_be_for_the_same_app(): void
    {
        $this->githubApp();
        $this->actingWith($this->user());
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        Http::preventStrayRequests();
        $id = self::APP_ID + 1;
        Http::fake(['https://api.github.com/app' => function () use (&$id) {
            return Http::response(['id' => $id, 'slug' => 'cloudfactory-test']);
        }]);
        $this->patchJson('/api/v1/github/app', ['privateKey' => $pem])->assertJsonValidationErrors(['privateKey' => 'This key is for a different GitHub App.']);
        $this->assertSame(self::githubKey(), GitHubAppRecord::first()->private_key);
        // The request has a JWT of the new key.
        Http::assertSent(function (Request $r) use ($pem) {
            $jwt = substr($r->header('Authorization')[0], 7);
            $claims = (array) JWT::decode($jwt, new Key(openssl_pkey_get_details(openssl_pkey_get_private($pem))['key'], 'RS256'));

            return $claims['iss'] === self::CLIENT_ID;
        });

        // A key that is not an RSA key of 2048 bits or more makes no request.
        $small = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 1024]);
        openssl_pkey_export($small, $smallPem);
        foreach (['not a key', $smallPem] as $bad) {
            $this->patchJson('/api/v1/github/app', ['privateKey' => $bad])->assertJsonValidationErrors(['privateKey' => 'Paste the private key of the app']);
        }
        Http::assertSentCount(1);

        $id = self::APP_ID;
        $this->patchJson('/api/v1/github/app', ['privateKey' => $pem, 'webhookSecret' => str_repeat('n', 32), 'clientSecret' => ''])->assertOk()
            ->assertJsonMissingPath('app.privateKey');
        $app = GitHubAppRecord::first();
        $this->assertSame([trim($pem), str_repeat('n', 32), self::CLIENT_SECRET], [trim($app->private_key), $app->webhook_secret, $app->client_secret]);
        $this->assertSame('Cloudfactory Test: private key, webhook secret', AuditEntry::where('action', 'Changed GitHub App')->value('target'));
        $this->patchJson('/api/v1/github/app', ['webhookSecret' => 'short'])->assertJsonValidationErrors('webhookSecret');
    }

    public function test_a_private_key_that_github_refuses_is_not_saved(): void
    {
        $this->githubApp();
        $this->actingWith($this->user());
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        Http::preventStrayRequests();
        Http::fake(['https://api.github.com/app' => Http::response(['message' => 'A JSON web token could not be decoded'], 401)]);
        $this->patchJson('/api/v1/github/app', ['privateKey' => $pem])
            ->assertJsonValidationErrors(['privateKey' => 'GitHub refused this key. Generate a new private key on the page of the app.']);
        $this->assertSame(self::githubKey(), GitHubAppRecord::first()->private_key);
        $this->assertSame(0, AuditEntry::where('action', 'Changed GitHub App')->count());
    }

    public function test_the_app_cannot_be_removed_while_websites_deploy_with_it(): void
    {
        $app = $this->githubApp();
        $website = $this->website($this->customer(), $this->server(), $this->image());
        $installation = $this->githubInstallation($app, $website->customer);
        $source = $this->githubSource($website, $installation);
        $this->actingWith($this->user());
        $this->deleteJson('/api/v1/github/app')->assertStatus(409)->assertJsonPath('message', '1 websites deploy with the GitHub App. Change their repository first.');
        $this->getJson('/api/v1/github/app')->assertJsonPath('app.installations', 1)->assertJsonPath('app.websites', 1);

        $source->update(['github_installation_id' => null, 'repository' => 'git@github.com:acme-example/api.git']);
        $this->deleteJson('/api/v1/github/app')->assertNoContent();
        $this->assertSame([0, 0], [GitHubAppRecord::count(), GitHubInstallation::count()]);
        $this->assertSame(1, AuditEntry::where('action', 'Removed GitHub App')->count());
        $this->getJson('/api/v1/github/app')->assertOk()->assertJsonPath('app', null)->assertJsonPath('webhookUrl', 'https://'.config('cloudfactory.panel_domain').'/api/v1/hooks/github');
        $this->deleteJson('/api/v1/github/app')->assertNotFound();
        $this->patchJson('/api/v1/github/app', ['webhookSecret' => str_repeat('w', 30)])->assertNotFound();
    }

    public function test_the_panel_works_with_no_app(): void
    {
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        $website = $this->website($this->customer(), $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]), $this->image());
        $this->actingWith($this->user(Role::Owner, $website->customer));
        Http::preventStrayRequests();
        Http::fake(['https://web-1.internal:7443/*' => Http::response(['jobId' => 'x'])]);
        $this->getJson('/api/v1/github/installations')->assertOk()->assertJsonPath('app', null)->assertJsonPath('data', []);
        $this->postJson('/api/v1/github/installations/connect')->assertStatus(409)->assertJsonPath('message', 'The panel has no GitHub App. Speak to your provider.');

        // An SSH source and its own webhook, as before.
        $source = $this->putJson("/api/v1/websites/{$website->id}/deploy", ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main', 'trigger' => 'webhook'])->assertOk()
            ->assertJsonPath('source.github', null)->json('source');
        $this->assertStringStartsWith('ssh-ed25519 ', $source['deployKey']);
        $this->putJson("/api/v1/websites/{$website->id}/deploy", ['repository' => 'acme/shop', 'branch' => 'main', 'githubInstallationId' => '01m7cqzs80tqfh6k0000000001'])
            ->assertJsonValidationErrors('githubInstallationId');
        $this->postJson("/api/v1/websites/{$website->id}/deploy/releases")->assertAccepted();
        $json = json_encode(['ref' => 'refs/heads/main', 'after' => str_repeat('b', 40)]);
        $this->app['auth']->forgetGuards();
        Release::query()->update(['state' => Release::READY]);
        $this->call('POST', (string) parse_url($source['webhookUrl'], PHP_URL_PATH), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_GITHUB_EVENT' => 'push', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $json, $source['webhookSecret']),
        ], $json)->assertAccepted()->assertJsonPath('status', 'started');
        // The app webhook has no app.
        $this->appHook('push', self::pushEvent())->assertNotFound()->assertJsonPath('message', 'The panel has no GitHub App.');
        $this->assertSame(2, Release::count());
        $this->assertNull(GitSource::first()->github_installation_id);
        Http::assertNothingSent();
    }
}
