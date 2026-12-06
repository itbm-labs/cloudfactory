<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\GitSource;
use App\Models\Preview;
use App\Models\Project;
use App\Models\ProjectEnvironment;
use App\Models\Release;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\JobOutcome;
use App\Services\Projects\Variables;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The preview websites of pull requests (App\Services\Previews). */
class PreviewTest extends TestCase
{
    private const AGENT = 'https://web-1.internal:7443/cloudfactory.agent.v1.AgentService/';

    private const GITHUB = ['X-GitHub-Event' => 'pull_request'];

    private function site(array $attributes = []): Website
    {
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);

        return $this->website($this->customer(), $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]), $this->image(), 'acme.example', $attributes);
    }

    private function finish(AgentJob $job, JobState $state, array $result = [], ?string $error = null): void
    {
        app(JobOutcome::class)->started($job);
        app(JobOutcome::class)->finish($job, $state, $error, $result);
    }

    /** The webhook secret of the website of the last call of previews(). */
    private string $secret = '';

    /** Connects the website to a repository, turns on the previews, and gives the path of the webhook. */
    private function previews(Website $website, array $settings = [], array $source = []): string
    {
        $deploy = $this->putJson("/api/v1/websites/{$website->id}/deploy", $source + ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main', 'buildCommands' => ['composer install --no-dev']])->assertOk()->json();
        $this->putJson("/api/v1/websites/{$website->id}/previews", $settings + ['enabled' => true, 'domain' => 'preview.acme.example'])->assertOk()->assertJsonPath('settings.enabled', true);
        $this->secret = $deploy['source']['webhookSecret'];

        return (string) parse_url($deploy['source']['webhookUrl'], PHP_URL_PATH);
    }

    /** Sends an event to the webhook with the signature of the webhook secret, as GitHub does. */
    private function hook(string $url, array $body, array $headers = [], ?string $secret = null): TestResponse
    {
        $json = (string) json_encode($body);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $json, $secret ?? $this->secret)];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', $url, [], [], [], $server, $json);
    }

    /** A pull request event of GitHub. */
    private function github(string $action, int $number = 7, array $more = []): array
    {
        return array_replace_recursive([
            'action' => $action,
            'number' => $number,
            'pull_request' => [
                'number' => $number,
                'title' => 'Add the CSV export',
                'html_url' => "https://github.com/acme/shop/pull/{$number}",
                'head' => ['ref' => 'feature/csv', 'sha' => str_repeat('a', 40), 'repo' => ['full_name' => 'acme/shop']],
                'base' => ['ref' => 'main', 'repo' => ['full_name' => 'acme/shop']],
            ],
        ], $more);
    }

    private function deployJob(Website $site): ?AgentJob
    {
        return AgentJob::where(['website_id' => $site->id, 'action' => AgentAction::Deploy])->latest()->orderByDesc('id')->first();
    }

    /**
     * Puts the website in the environment "production" of a project of its customer
     * (docs/projects.md). $variables has the shared variables, by "project" or by the name of an
     * environment.
     *
     * @param  list<string>  $names  the environments of the project
     * @return array<string, ProjectEnvironment> the environments, by name
     */
    private function inProject(Website $website, array $names, array $variables = []): array
    {
        $project = Project::create(['customer_id' => $website->customer_id, 'name' => 'Shop', 'environment' => $variables['project'] ?? []]);
        $environments = [];
        foreach ($names as $name) {
            $environments[$name] = $project->environments()->create(['name' => $name, 'environment' => $variables[$name] ?? []]);
        }
        $website->update(['project_environment_id' => $environments['production']->id]);

        return $environments;
    }

    /**
     * Variables with the names PREFIX_0, PREFIX_1 and so on.
     *
     * @return array<string, string>
     */
    private static function many(string $prefix, int $count): array
    {
        $variables = [];
        for ($i = 0; $i < $count; $i++) {
            $variables["{$prefix}_{$i}"] = 'x';
        }

        return $variables;
    }

    /** The jobs SetRuntime of a website. */
    private function runtimeJobs(Website $website): int
    {
        return AgentJob::where(['website_id' => $website->id, 'action' => AgentAction::SetRuntime])->count();
    }

    public function test_the_settings_need_a_git_source_and_a_domain_that_the_customer_controls(): void
    {
        $website = $this->site();
        $owner = $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->getJson("/api/v1/websites/{$website->id}/previews")->assertOk()->assertJsonPath('settings', null)
            ->assertJsonPath('suggestedDomain', 'preview.acme.example')->assertJsonPath('previews', []);
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true, 'domain' => 'preview.acme.example'])->assertJsonValidationErrors('enabled');

        $this->putJson("/api/v1/websites/{$website->id}/deploy", ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main'])->assertOk();
        $this->getJson("/api/v1/websites/{$website->id}/previews")->assertJsonPath('settings', ['enabled' => false, 'domain' => null, 'limit' => 3, 'copyEnvironment' => false]);
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true])->assertJsonValidationErrors('domain');
        // The customer does not control a different domain, the panel domain or a name that is too long.
        foreach (['preview.other.example', config('cloudfactory.panel_domain'), str_repeat('a', 60).'.'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.'.str_repeat('d', 60).'.acme.example', 'bad_name.acme.example'] as $domain) {
            $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true, 'domain' => $domain])->assertJsonValidationErrors('domain');
        }
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true, 'domain' => 'preview.acme.example', 'limit' => 11])->assertJsonValidationErrors('limit');
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true, 'domain' => 'preview.acme.example', 'limit' => 5, 'copyEnvironment' => true])
            ->assertOk()->assertJsonPath('settings', ['enabled' => true, 'domain' => 'preview.acme.example', 'limit' => 5, 'copyEnvironment' => true]);
        $this->assertTrue(AuditEntry::where(['action' => 'Turned on previews', 'user_id' => $owner->id])->exists());

        // A private website has no public address.
        $private = $this->website($website->customer, $website->server, $website->image, 'queue-a1b2.internal', ['kind' => Website::PRIVATE]);
        $this->putJson("/api/v1/websites/{$private->id}/deploy", ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main'])->assertOk();
        $this->putJson("/api/v1/websites/{$private->id}/previews", ['enabled' => true, 'domain' => 'preview.acme.example'])->assertJsonValidationErrors('enabled');

        // A different customer cannot see the previews.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Owner, $this->customer()));
        $this->getJson("/api/v1/websites/{$website->id}/previews")->assertNotFound();
    }

    public function test_a_pull_request_makes_a_preview_that_deploys_its_branch_and_goes_when_it_closes(): void
    {
        // The website is blocked at its bandwidth limit, and its server does not apply its files
        // limit. It has SFTP access and the SSH shell.
        $website = $this->site(['environment' => ['APP_KEY' => 'live-key'], 'bandwidth_blocked' => true, 'limits_not_applied' => ['inodes'], 'sftp_enabled' => true, 'sftp_keys' => ['ssh-ed25519 AAAA test'], 'sftp_shell' => true]);
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = $this->previews($website);
        $this->putJson("/api/v1/websites/{$website->id}/deploy/secrets/NPM_TOKEN", ['value' => 's3cret-value'])->assertOk();
        $this->app['auth']->forgetGuards();

        $answer = $this->hook($url, $this->github('opened'), self::GITHUB)->assertAccepted()->assertJsonPath('status', 'started')->json();
        $site = Website::findOrFail($answer['previewWebsiteId']);
        $this->assertSame(['pr-7.preview.acme.example', 'starting', $website->server_id, $website->image_id, $website->plan_id], [$site->name, $site->status->value, $site->server_id, $site->image_id, $site->plan_id]);
        $this->assertSame('Preview of acme.example, pull request #7', $site->application);
        // The preview is not blocked, and its server did not report it yet.
        $this->assertSame([false, null], [$site->bandwidth_blocked, $site->limits_not_applied]);
        // The name is verified at once: the customer controls the domain of the previews.
        $this->assertNotNull($site->domains()->first()->verified_at);
        // The preview does not get the variables and the secrets of the website by default.
        $this->assertSame([], $site->variables());
        // The preview does not get the SFTP access and the SSH shell of the website.
        $this->assertSame([false, null, false], [$site->sftp_enabled, $site->sftp_keys, $site->sftp_shell]);
        $own = $site->gitSource;
        $this->assertSame(['git@github.com:acme/shop.git', 'feature/csv', 'manual', [], $website->gitSource->public_key], [$own->repository, $own->branch, $own->trigger, $own->secrets, $own->public_key]);
        $create = AgentJob::where(['website_id' => $site->id, 'action' => AgentAction::CreateWebsite])->firstOrFail();
        $this->assertSame('Create preview of pull request #7', $create->title);
        $this->assertSame([['name' => 'pr-7.preview.acme.example', 'kind' => 'primary']], $create->payload['website']['domains']);
        $this->actingWith($this->user());
        $this->assertSame(['websiteId' => $website->id, 'number' => 7, 'branch' => 'feature/csv', 'title' => 'Add the CSV export', 'url' => 'https://github.com/acme/shop/pull/7'],
            $this->getJson("/api/v1/websites/{$site->id}")->assertOk()->json('data.previewOf'));
        $this->app['auth']->forgetGuards();

        // New commits while the panel makes the website: the first deploy gets them.
        $this->hook($url, $this->github('synchronize'), self::GITHUB)->assertAccepted()->assertJsonPath('status', 'waiting');
        $this->assertNull($this->deployJob($site));

        // The website is made: the first deploy starts, with the head branch and the key.
        $this->finish($create, JobState::Succeeded, ['dnsPointsHere' => true]);
        $deploy = $this->deployJob($site);
        $this->assertSame(['feature/csv', 'git@github.com:acme/shop.git', 'webhook'], [$deploy->payload['branch'], $deploy->payload['repository'], Release::find($deploy->payload['releaseId'])->trigger]);
        Http::fake([self::AGENT.'Deploy' => Http::response(['jobId' => $deploy->id])]);
        (new SendJobToAgent($deploy->id))->handle(app(AgentClient::class));
        Http::assertSent(fn ($r) => str_starts_with($r['deployKey'], '-----BEGIN OPENSSH PRIVATE KEY-----') && (array) $r['secrets'] === []);

        // New commits during the deploy: the panel deploys again after it.
        $this->hook($url, $this->github('synchronize', more: ['pull_request' => ['title' => 'Add the CSV and the PDF export']]), self::GITHUB)->assertAccepted()->assertJsonPath('status', 'queued');
        $this->assertSame([true, 'Add the CSV and the PDF export'], [Preview::first()->deploy_again, Preview::first()->title]);
        $this->travel(1)->minutes();
        $this->finish($deploy, JobState::Succeeded, ['commit' => str_repeat('b', 40), 'message' => 'Add the export', 'removed' => []]);
        $again = $this->deployJob($site);
        $this->assertNotSame($deploy->id, $again->id);
        $this->assertFalse(Preview::first()->deploy_again);
        $this->finish($again, JobState::Succeeded, ['commit' => str_repeat('c', 40), 'message' => 'Add the PDF export', 'removed' => []]);

        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->getJson("/api/v1/websites/{$website->id}/previews")->assertOk()
            ->assertJsonPath('previews.0.number', 7)->assertJsonPath('previews.0.name', 'pr-7.preview.acme.example')->assertJsonPath('previews.0.state', 'live')
            ->assertJsonPath('previews.0.release.commit', str_repeat('c', 40))->assertJsonPath('previews.0.url', 'https://github.com/acme/shop/pull/7');
        // The Git source of a preview comes from the website of the pull request.
        $this->putJson("/api/v1/websites/{$site->id}/deploy", ['repository' => 'git@github.com:acme/other.git', 'branch' => 'main'])->assertJsonValidationErrors('repository');
        $this->putJson("/api/v1/websites/{$site->id}/previews", ['enabled' => true, 'domain' => 'preview.acme.example'])->assertJsonValidationErrors('repository');
        $this->getJson("/api/v1/websites/{$site->id}/previews")->assertJsonPath('settings', null);
        $this->app['auth']->forgetGuards();

        // A new title changes only the title.
        $this->hook($url, $this->github('edited', more: ['pull_request' => ['title' => 'Export the orders']]), self::GITHUB)->assertOk()->assertJsonPath('status', 'updated');
        $this->assertSame('Export the orders', Preview::first()->title);

        // The pull request closes: the panel removes the preview website.
        $this->hook($url, $this->github('closed'), self::GITHUB)->assertAccepted()->assertJsonPath('status', 'removing');
        $removal = AgentJob::where(['website_id' => $site->id, 'action' => AgentAction::DeleteWebsite])->firstOrFail();
        $this->assertTrue(AuditEntry::where(['action' => 'Removed preview', 'target' => 'pr-7.preview.acme.example'])->exists());
        $this->hook($url, $this->github('closed'), self::GITHUB)->assertAccepted();
        $this->assertSame(1, AgentJob::where(['website_id' => $site->id, 'action' => AgentAction::DeleteWebsite])->count());
        $this->finish($removal, JobState::Succeeded);
        $this->assertSame([0, 1], [Preview::count(), Website::count()]);
        $this->hook($url, $this->github('closed'), self::GITHUB)->assertOk()->assertJsonPath('status', 'ignored');
    }

    public function test_the_panel_ignores_forks_other_branches_and_events_when_the_previews_are_off(): void
    {
        $website = $this->site();
        $this->actingWith($this->user());
        $url = $this->previews($website);
        $this->app['auth']->forgetGuards();

        $fork = $this->github('opened', more: ['pull_request' => ['head' => ['repo' => ['full_name' => 'mallory/shop']]]]);
        $this->hook($url, $fork, self::GITHUB)->assertOk()->assertJsonPath('status', 'ignored');
        $deleted = $this->github('opened');
        $deleted['pull_request']['head']['repo'] = null;
        $this->hook($url, $deleted, self::GITHUB)->assertOk()->assertJsonPath('status', 'ignored');
        $this->hook($url, $this->github('opened', more: ['pull_request' => ['base' => ['ref' => 'develop']]]), self::GITHUB)->assertOk()->assertJsonPath('status', 'ignored');
        $this->hook($url, $this->github('labeled'), self::GITHUB)->assertOk()->assertJsonPath('status', 'ignored');
        // A branch name that is not correct.
        $this->hook($url, $this->github('opened', more: ['pull_request' => ['head' => ['ref' => '--upload-pack=x']]]), self::GITHUB)->assertJsonValidationErrors('branch');
        $this->hook($url, $this->github('opened', 0), self::GITHUB)->assertJsonValidationErrors('number');
        $this->assertSame(0, Preview::count());

        // The trigger is "manual": a push does not deploy, but a pull request makes a preview.
        $this->hook($url, ['ref' => 'refs/heads/main'])->assertOk()->assertJsonPath('status', 'ignored');
        $this->assertSame(0, Release::count());
        $this->hook($url, $this->github('opened'), self::GITHUB)->assertAccepted()->assertJsonPath('status', 'started');

        // A request with no correct signature changes nothing.
        $this->hook($url, $this->github('opened', 8), self::GITHUB, 'not-the-secret')->assertUnauthorized();
        $this->assertSame(1, Preview::count());

        // A suspended customer gets no new preview.
        $website->customer->update(['suspended' => true]);
        $this->hook($url, $this->github('opened', 8), self::GITHUB)->assertStatus(409);
        $website->customer->update(['suspended' => false]);

        // The previews go off: the panel removes them, and a pull request makes no preview.
        $this->actingWith($this->user());
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => false])->assertOk()->assertJsonPath('settings.enabled', false);
        $this->assertSame(1, AgentJob::where('action', AgentAction::DeleteWebsite)->count());
        $this->app['auth']->forgetGuards();
        $this->hook($url, $this->github('opened', 9), self::GITHUB)->assertOk()->assertJsonPath('status', 'ignored');
        GitSource::where('website_id', $website->id)->update(['trigger' => GitSource::WEBHOOK]);
        $this->hook($url, $this->github('opened', 9), self::GITHUB)->assertOk()->assertJsonPath('status', 'ignored');
        // A pull request event never deploys the branch of the website.
        $this->assertSame(0, Release::where('website_id', $website->id)->count());
    }

    public function test_gitlab_gitea_and_bitbucket_events(): void
    {
        $website = $this->site();
        $this->actingWith($this->user());
        $url = $this->previews($website, ['limit' => 10]);
        $this->app['auth']->forgetGuards();

        $gitlab = fn (string $action, array $more = []) => ['object_kind' => 'merge_request', 'object_attributes' => $more + [
            'iid' => 3, 'action' => $action, 'source_branch' => 'fix-login', 'target_branch' => 'main', 'source_project_id' => 5, 'target_project_id' => 5,
            'title' => 'Fix the login', 'url' => 'https://gitlab.com/acme/shop/-/merge_requests/3',
        ]];
        $headers = ['X-Gitlab-Event' => 'Merge Request Hook'];
        $this->hook($url, $gitlab('open', ['source_project_id' => 6]), $headers)->assertOk()->assertJsonPath('status', 'ignored');
        $this->hook($url, $gitlab('open'), $headers)->assertAccepted()->assertJsonPath('status', 'started');
        $this->hook($url, $gitlab('update', ['title' => 'Fix the sign-in']), $headers)->assertOk()->assertJsonPath('status', 'updated');
        $this->hook($url, $gitlab('update', ['oldrev' => str_repeat('a', 40), 'title' => 'Fix the sign-in']), $headers)->assertAccepted()->assertJsonPath('status', 'waiting');
        $this->hook($url, $gitlab('approved'), $headers)->assertOk()->assertJsonPath('status', 'ignored');
        $this->assertSame(['fix-login', 'Fix the sign-in'], [Preview::where('number', 3)->value('branch'), Preview::where('number', 3)->value('title')]);
        $this->hook($url, $gitlab('merge'), $headers)->assertAccepted()->assertJsonPath('status', 'removing');

        $gitea = $this->github('opened', 4, ['pull_request' => ['head' => ['ref' => 'docs'], 'html_url' => 'https://git.example/acme/shop/pulls/4']]);
        $this->hook($url, $gitea, ['X-Gitea-Event' => 'pull_request', 'X-GitHub-Event' => 'pull_request'])->assertAccepted()->assertJsonPath('status', 'started');
        $this->hook($url, ['action' => 'synchronized'] + $gitea, ['X-Forgejo-Event' => 'pull_request'])->assertAccepted()->assertJsonPath('status', 'waiting');
        $this->assertSame('docs', Preview::where('number', 4)->value('branch'));
        // A push event of Gitea is not a pull request.
        $this->hook($url, ['ref' => 'refs/heads/main'], ['X-Gitea-Event' => 'push'])->assertOk()->assertJsonPath('status', 'ignored');

        $bitbucket = ['pullrequest' => [
            'id' => 5, 'title' => 'Faster search', 'links' => ['html' => ['href' => 'https://bitbucket.org/acme/shop/pull-requests/5']],
            'source' => ['branch' => ['name' => 'search'], 'repository' => ['full_name' => 'acme/shop']],
            'destination' => ['branch' => ['name' => 'main'], 'repository' => ['full_name' => 'acme/shop']],
        ]];
        $this->hook($url, $bitbucket, ['X-Event-Key' => 'pullrequest:created'])->assertAccepted()->assertJsonPath('status', 'started');
        $this->assertSame(['search', 'https://bitbucket.org/acme/shop/pull-requests/5'], [Preview::where('number', 5)->value('branch'), Preview::where('number', 5)->value('url')]);
        $this->hook($url, $bitbucket, ['X-Event-Key' => 'pullrequest:rejected'])->assertAccepted()->assertJsonPath('status', 'removing');
    }

    public function test_the_limits_keep_the_cause_and_the_next_event_tries_again(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = $this->previews($website, ['limit' => 1]);
        $this->app['auth']->forgetGuards();

        $this->hook($url, $this->github('opened', 1), self::GITHUB)->assertAccepted();
        $this->hook($url, $this->github('opened', 2), self::GITHUB)->assertOk()->assertJsonPath('status', 'failed')
            ->assertJsonPath('message', 'The limit of the previews of this website is 1. Close a pull request, or change the limit.');
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->getJson("/api/v1/websites/{$website->id}/previews")->assertJsonPath('previews.1.number', 2)->assertJsonPath('previews.1.state', 'failed')
            ->assertJsonPath('previews.1.websiteId', null)->assertJsonPath('previews.1.error', 'The limit of the previews of this website is 1. Close a pull request, or change the limit.');

        // The plan of the customer limits the previews too: each one is a website of the plan.
        $website->customer->plan->update(['websites' => 2]);
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true, 'limit' => 5])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->hook($url, $this->github('synchronize', 2), self::GITHUB)->assertOk()->assertJsonPath('status', 'failed')->assertJsonPath('message', 'The Business plan allows 2 websites.');

        $website->customer->plan->update(['websites' => 10]);
        $this->hook($url, $this->github('synchronize', 2), self::GITHUB)->assertAccepted()->assertJsonPath('status', 'started');
        $this->assertNull(Preview::where('number', 2)->value('error'));

        // A preview with no website goes at once when its pull request closes.
        Preview::create(['website_id' => $website->id, 'number' => 3, 'branch' => 'x', 'error' => 'The website has 2 previews.']);
        $this->hook($url, $this->github('closed', 3), self::GITHUB)->assertAccepted();
        $this->assertFalse(Preview::where('number', 3)->exists());
    }

    public function test_the_previews_get_the_variables_and_the_secrets_only_when_the_settings_permit_it(): void
    {
        $website = $this->site(['environment' => ['APP_KEY' => 'live-key']]);
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = $this->previews($website, ['copyEnvironment' => true]);
        $this->putJson("/api/v1/websites/{$website->id}/deploy/secrets/NPM_TOKEN", ['value' => 's3cret-value'])->assertOk();
        $this->app['auth']->forgetGuards();

        $site = Website::findOrFail($this->hook($url, $this->github('opened'), self::GITHUB)->assertAccepted()->json('previewWebsiteId'));
        $this->assertSame(['APP_KEY' => 'live-key'], $site->variables());
        $this->assertSame(['NPM_TOKEN' => 's3cret-value'], $site->gitSource->secrets);
    }

    public function test_a_preview_follows_the_setting_and_the_environment_of_its_website(): void
    {
        $website = $this->site(['environment' => ['APP_KEY' => 'live-key']]);
        $environments = $this->inProject($website, ['production', 'staging'], ['project' => ['MAIL_FROM' => 'shop@acme.example'], 'production' => ['DB_PASSWORD' => 'live'], 'staging' => ['APP_ENV' => 'staging']]);
        ['production' => $production, 'staging' => $staging] = $environments;
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = $this->previews($website, ['copyEnvironment' => true]);
        $this->putJson("/api/v1/websites/{$website->id}/deploy/secrets/NPM_TOKEN", ['value' => 's3cret-value'])->assertOk();
        $this->app['auth']->forgetGuards();

        // The project has no environment "preview", and the setting is on: the preview goes to
        // the environment of its website.
        $site = Website::findOrFail($this->hook($url, $this->github('opened'), self::GITHUB)->assertAccepted()->json('previewWebsiteId'));
        $this->assertSame($production->id, $site->project_environment_id);
        $this->assertSame(['APP_KEY' => 'live-key', 'DB_PASSWORD' => 'live', 'MAIL_FROM' => 'shop@acme.example'], Variables::forWebsite($site));

        // The setting goes off: the preview leaves the environment at once, and loses the
        // variables and the secrets of the website.
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true, 'copyEnvironment' => false])->assertOk()->assertJsonPath('settings.copyEnvironment', false);
        $site->refresh();
        $this->assertSame([null, [], []], [$site->project_environment_id, $site->variables(), $site->gitSource->secrets]);
        $this->assertSame(['Apply environment variables'], AgentJob::where(['website_id' => $site->id, 'action' => AgentAction::SetRuntime])->pluck('title')->all());
        // A new live value does not go to the preview.
        $answer = $this->patchJson("/api/v1/project-environments/{$production->id}/environment", ['variables' => ['DB_PASSWORD' => 'new-live']])->assertAccepted()->json();
        $this->assertSame([$website->id], array_column($answer['jobs'], 'websiteId'));
        // The same setting again changes nothing.
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true, 'copyEnvironment' => false])->assertOk();
        $this->assertSame(1, $this->runtimeJobs($site));

        // The setting goes on again, and the website goes to a different environment: the
        // preview follows it, in the same request.
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true, 'copyEnvironment' => true])->assertOk();
        $this->assertSame([$production->id, 2], [$site->fresh()->project_environment_id, $this->runtimeJobs($site)]);
        $this->putJson("/api/v1/websites/{$website->id}/project", ['environmentId' => $staging->id])->assertAccepted()->assertJsonPath('job.websiteId', $website->id);
        $this->assertSame([$staging->id, 3], [$site->fresh()->project_environment_id, $this->runtimeJobs($site)]);
        $this->assertSame(['APP_ENV' => 'staging', 'APP_KEY' => 'live-key', 'MAIL_FROM' => 'shop@acme.example'], Variables::forWebsite($site->fresh()));

        // With an environment "preview", the preview goes to it.
        $preview = $production->project->environments()->create(['name' => ProjectEnvironment::PREVIEW, 'environment' => ['APP_ENV' => 'preview']]);
        $this->putJson("/api/v1/websites/{$website->id}/project", ['environmentId' => $production->id])->assertAccepted();
        $this->assertSame([$preview->id, 4], [$site->fresh()->project_environment_id, $this->runtimeJobs($site)]);
        // A user cannot put a preview in a different environment. With the setting on, a user
        // cannot change its variables either: the next deploy would set them again.
        $this->putJson("/api/v1/websites/{$site->id}/project", ['environmentId' => $staging->id])
            ->assertJsonValidationErrors(['environmentId' => 'This website is the preview of pull request #7. Change the project of acme.example.']);
        $this->patchJson("/api/v1/websites/{$site->id}/environment", ['variables' => ['DATABASE_URL' => 'sandbox-db']])
            ->assertJsonValidationErrors(['variables' => 'This website is the preview of pull request #7, and it gets the environment variables of acme.example. Change them there, or turn off this setting of the previews.']);
        $this->assertSame(['APP_KEY' => 'live-key'], $site->fresh()->variables());

        // The environment of the website goes: the website and its preview leave the project.
        $answer = $this->deleteJson("/api/v1/project-environments/{$production->id}")->assertAccepted()->json();
        $this->assertEqualsCanonicalizing([$website->id, $site->id], array_column($answer['jobs'], 'websiteId'));
        $this->assertSame([null, ['APP_KEY' => 'live-key']], [$site->fresh()->project_environment_id, Variables::forWebsite($site->fresh())]);
        // The website goes back to the project, and the preview goes to the environment "preview".
        $this->putJson("/api/v1/websites/{$website->id}/project", ['environmentId' => $staging->id])->assertAccepted();
        $this->assertSame($preview->id, $site->fresh()->project_environment_id);
    }

    public function test_with_the_setting_off_a_preview_keeps_the_variables_that_a_user_gives_to_it(): void
    {
        $website = $this->site(['environment' => ['APP_KEY' => 'live-key']]);
        $owner = $this->user(Role::Owner, $website->customer);
        $this->actingWith($owner);
        $url = $this->previews($website);
        $this->app['auth']->forgetGuards();
        $site = Website::findOrFail($this->hook($url, $this->github('opened'), self::GITHUB)->assertAccepted()->json('previewWebsiteId'));
        $this->assertSame([], $site->variables());

        // The owner gives the preview a database of its own. A new commit keeps it.
        $this->actingWith($owner);
        $this->patchJson("/api/v1/websites/{$site->id}/environment", ['variables' => ['DATABASE_URL' => 'sandbox-db']])->assertAccepted();
        $this->app['auth']->forgetGuards();
        $this->finish(AgentJob::where(['website_id' => $site->id, 'action' => AgentAction::CreateWebsite])->firstOrFail(), JobState::Succeeded, ['dnsPointsHere' => true]);
        $this->finish($this->deployJob($site), JobState::Succeeded, ['commit' => str_repeat('b', 40), 'message' => 'First', 'removed' => []]);
        $this->hook($url, $this->github('synchronize'), self::GITHUB)->assertAccepted()->assertJsonPath('status', 'started');
        $this->assertSame(['DATABASE_URL' => 'sandbox-db'], $site->fresh()->variables());

        // The setting goes on: the preview gets the variables of its website. It goes off again:
        // the preview loses them.
        $this->actingWith($owner);
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true, 'copyEnvironment' => true])->assertOk();
        $this->assertSame(['APP_KEY' => 'live-key'], $site->fresh()->variables());
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true, 'copyEnvironment' => false])->assertOk();
        $this->assertSame([], $site->fresh()->variables());
    }

    public function test_a_preview_never_goes_to_the_environment_of_its_website_in_place_of_preview(): void
    {
        // The website has 10 + 0 + 40 = 50 variables in the environment "production".
        $website = $this->site(['environment' => self::many('OWN', 40)]);
        ['preview' => $preview] = $this->inProject($website, ['production', 'preview'], ['project' => self::many('PROJECT', 10), 'preview' => self::many('PREVIEW', 5)]);
        $owner = $this->user(Role::Owner, $website->customer);
        $this->actingWith($owner);
        $url = $this->previews($website);
        $this->app['auth']->forgetGuards();

        // The preview has 10 + 5 variables in the environment "preview".
        $site = Website::findOrFail($this->hook($url, $this->github('opened'), self::GITHUB)->assertAccepted()->json('previewWebsiteId'));
        $this->assertSame([$preview->id, 15], [$site->project_environment_id, count(Variables::forWebsite($site))]);

        // With the variables of the website, it would have 55 variables there. The panel refuses
        // the setting.
        $tooMany = 'The website pr-7.preview.acme.example would have 55 environment variables with the variables of its project. A website can have 50. Remove some variables first.';
        $this->actingWith($owner);
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true, 'copyEnvironment' => true])->assertJsonValidationErrors(['copyEnvironment' => $tooMany]);
        $this->assertSame([$preview->id, 15, 0], [$site->fresh()->project_environment_id, count(Variables::forWebsite($site->fresh())), $this->runtimeJobs($site)]);
        $this->getJson("/api/v1/websites/{$website->id}/previews")->assertJsonPath('settings.copyEnvironment', false);

        // With the setting on, the panel makes no preview that does not fit in "preview".
        GitSource::where('website_id', $website->id)->update(['preview_environment' => true]);
        $this->app['auth']->forgetGuards();
        $this->hook($url, $this->github('opened', 8), self::GITHUB)->assertOk()->assertJsonPath('status', 'failed')
            ->assertJsonPath('message', str_replace('pr-7', 'pr-8', $tooMany));
        $this->assertFalse(Website::where('name', 'pr-8.preview.acme.example')->exists());
        $this->assertSame([null, str_replace('pr-7', 'pr-8', $tooMany)], [Preview::where('number', 8)->value('preview_website_id'), Preview::where('number', 8)->value('error')]);
    }

    public function test_each_deploy_of_a_preview_stays_in_the_limit_of_the_variables(): void
    {
        // The website has 10 + 1 + 35 = 46 variables in the environment "production". The
        // preview has 10 + 5 + 35 = 50 variables in the environment "preview", with a different
        // DB_PASSWORD.
        $website = $this->site(['environment' => self::many('OWN', 35)]);
        ['preview' => $preview] = $this->inProject($website, ['production', 'preview'],
            ['project' => self::many('PROJECT', 10), 'production' => ['DB_PASSWORD' => 'live'], 'preview' => ['DB_PASSWORD' => 'sandbox'] + self::many('PREVIEW', 4)]);
        $owner = $this->user(Role::Owner, $website->customer);
        $this->actingWith($owner);
        $url = $this->previews($website, ['copyEnvironment' => true]);
        $this->app['auth']->forgetGuards();
        $site = Website::findOrFail($this->hook($url, $this->github('opened'), self::GITHUB)->assertAccepted()->json('previewWebsiteId'));
        $this->assertSame([$preview->id, 50], [$site->project_environment_id, count(Variables::forWebsite($site))]);
        $this->finish(AgentJob::where(['website_id' => $site->id, 'action' => AgentAction::CreateWebsite])->firstOrFail(), JobState::Succeeded, ['dnsPointsHere' => true]);
        $first = $this->deployJob($site);
        $this->finish($first, JobState::Succeeded, ['commit' => str_repeat('b', 40), 'message' => 'Add the export', 'removed' => []]);

        // The website gets one more variable: it has 47. In the environment "preview", the
        // preview would have 51. The panel keeps the cause and sends no deploy. The preview
        // stays in "preview", so it does not get the live DB_PASSWORD.
        $this->actingWith($owner);
        $this->patchJson("/api/v1/websites/{$website->id}/environment", ['variables' => ['MORE' => 'x']])->assertAccepted();
        $this->app['auth']->forgetGuards();
        $this->hook($url, $this->github('synchronize'), self::GITHUB)->assertOk()->assertJsonPath('status', 'failed')
            ->assertJsonPath('message', 'The website pr-7.preview.acme.example would have 51 environment variables with the variables of its project. A website can have 50. Remove some variables first.');
        $variables = Variables::forWebsite($site->fresh());
        $this->assertSame([$preview->id, 50, 'sandbox'], [$site->fresh()->project_environment_id, count($variables), $variables['DB_PASSWORD']]);
        $this->assertSame($first->id, $this->deployJob($site)->id);
        $this->assertNotNull(Preview::first()->error);

        // With one variable less, the next push deploys the preview.
        $this->actingWith($owner);
        $this->patchJson("/api/v1/websites/{$website->id}/environment", ['variables' => ['MORE' => null]])->assertAccepted();
        $this->app['auth']->forgetGuards();
        $this->hook($url, $this->github('synchronize'), self::GITHUB)->assertAccepted()->assertJsonPath('status', 'started');
        $deploy = $this->deployJob($site);
        Http::fake([self::AGENT.'Deploy' => Http::response(['jobId' => $deploy->id])]);
        (new SendJobToAgent($deploy->id))->handle(app(AgentClient::class));
        Http::assertSent(fn ($r) => count((array) $r['website']['environment']) === 50 && ((array) $r['website']['environment'])['DB_PASSWORD'] === 'sandbox');
        $this->assertNull(Preview::first()->error);
    }

    public function test_the_previews_follow_a_new_or_a_lost_environment_preview(): void
    {
        $website = $this->site(['environment' => ['APP_KEY' => 'live-key']]);
        ['production' => $production, 'preview' => $preview] = $this->inProject($website, ['production', 'preview'], ['production' => ['DB_PASSWORD' => 'live'], 'preview' => ['APP_ENV' => 'preview']]);
        $owner = $this->user(Role::Owner, $website->customer);
        $this->actingWith($owner);
        $url = $this->previews($website);
        $this->app['auth']->forgetGuards();
        $site = Website::findOrFail($this->hook($url, $this->github('opened'), self::GITHUB)->assertAccepted()->json('previewWebsiteId'));
        $this->assertSame([$preview->id, ['APP_ENV' => 'preview']], [$site->project_environment_id, Variables::forWebsite($site)]);

        // The environment "preview" gets a different name. With the setting off, the preview is
        // then in no project, and the new values of that environment do not go to it.
        $this->actingWith($owner);
        $this->patchJson("/api/v1/project-environments/{$preview->id}", ['name' => 'qa'])->assertOk()->assertJsonPath('environments.1.name', 'qa');
        $this->assertSame([null, [], 1], [$site->fresh()->project_environment_id, Variables::forWebsite($site->fresh()), $this->runtimeJobs($site)]);
        $this->patchJson("/api/v1/project-environments/{$preview->id}/environment", ['variables' => ['QA_SECRET' => 'q']])->assertOk()->assertJsonPath('jobs', []);
        // A different name changes nothing.
        $this->patchJson("/api/v1/project-environments/{$production->id}", ['name' => 'live'])->assertOk();
        $this->patchJson("/api/v1/project-environments/{$production->id}", ['name' => 'production'])->assertOk();
        $this->assertSame(1, $this->runtimeJobs($site));

        // The name "preview" comes back, and the preview goes to the environment again.
        $this->patchJson("/api/v1/project-environments/{$preview->id}", ['name' => ProjectEnvironment::PREVIEW])->assertOk();
        $this->assertSame([$preview->id, ['APP_ENV' => 'preview', 'QA_SECRET' => 'q'], 2], [$site->fresh()->project_environment_id, Variables::forWebsite($site->fresh()), $this->runtimeJobs($site)]);

        // With the setting on and no environment "preview", the preview is in the environment of
        // its website.
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true, 'copyEnvironment' => true])->assertOk();
        $this->deleteJson("/api/v1/project-environments/{$preview->id}")->assertAccepted();
        $this->assertSame([$production->id, 'live', 4], [$site->fresh()->project_environment_id, Variables::forWebsite($site->fresh())['DB_PASSWORD'], $this->runtimeJobs($site)]);
        // A new environment "preview" gets the preview at once. A new live value then does not
        // go to it.
        $this->postJson("/api/v1/projects/{$production->project_id}/environments", ['name' => ProjectEnvironment::PREVIEW])->assertCreated();
        $added = ProjectEnvironment::where(['project_id' => $production->project_id, 'name' => ProjectEnvironment::PREVIEW])->value('id');
        $this->assertSame([$added, ['APP_KEY' => 'live-key'], 5], [$site->fresh()->project_environment_id, Variables::forWebsite($site->fresh()), $this->runtimeJobs($site)]);
        $answer = $this->patchJson("/api/v1/project-environments/{$production->id}/environment", ['variables' => ['DB_PASSWORD' => 'new-live']])->assertAccepted()->json();
        $this->assertSame([$website->id], array_column($answer['jobs'], 'websiteId'));
    }

    public function test_a_preview_that_the_panel_removes_follows_the_setting_with_no_new_container(): void
    {
        $website = $this->site(['environment' => ['APP_KEY' => 'live-key']]);
        ['production' => $production] = $this->inProject($website, ['production'], ['production' => ['DB_PASSWORD' => 'live']]);
        $owner = $this->user(Role::Owner, $website->customer);
        $this->actingWith($owner);
        $url = $this->previews($website, ['copyEnvironment' => true]);
        $this->putJson("/api/v1/websites/{$website->id}/deploy/secrets/NPM_TOKEN", ['value' => 's3cret-value'])->assertOk();
        $this->app['auth']->forgetGuards();
        $seven = Website::findOrFail($this->hook($url, $this->github('opened'), self::GITHUB)->assertAccepted()->json('previewWebsiteId'));
        $eight = Website::findOrFail($this->hook($url, $this->github('opened', 8), self::GITHUB)->assertAccepted()->json('previewWebsiteId'));
        $this->hook($url, $this->github('closed', 8), self::GITHUB)->assertAccepted()->assertJsonPath('status', 'removing');

        // The setting goes off while the panel removes the preview of #8. That preview leaves
        // the environment of the website too, but gets no new container.
        $this->actingWith($owner);
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true, 'copyEnvironment' => false])->assertOk();
        $this->assertSame([[null, [], []], [null, [], []]], array_map(fn (Website $w) => [$w->fresh()->project_environment_id, $w->fresh()->variables(), $w->fresh()->gitSource->secrets], [$seven, $eight]));
        $this->assertSame([1, 0], [$this->runtimeJobs($seven), $this->runtimeJobs($eight)]);

        // The previews go off with the setting: the panel removes them, with no new container
        // first. The preview leaves the environment of the website at once.
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true, 'copyEnvironment' => true])->assertOk();
        $this->assertSame([$production->id, 2], [$seven->fresh()->project_environment_id, $this->runtimeJobs($seven)]);
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => false, 'copyEnvironment' => false])->assertOk();
        $this->assertSame([null, [], [], 2], [$seven->fresh()->project_environment_id, $seven->fresh()->variables(), $seven->fresh()->gitSource->secrets, $this->runtimeJobs($seven)]);

        // The removal fails, and the preview stays. A new live value does not go to it.
        $this->finish(AgentJob::where(['website_id' => $seven->id, 'action' => AgentAction::DeleteWebsite])->firstOrFail(), JobState::Failed, [], 'The agent could not remove the website.');
        $this->assertTrue(Preview::where('number', 7)->exists());
        $answer = $this->patchJson("/api/v1/project-environments/{$production->id}/environment", ['variables' => ['DB_PASSWORD' => 'new-live']])->assertAccepted()->json();
        $this->assertSame([$website->id], array_column($answer['jobs'], 'websiteId'));
    }

    public function test_a_user_makes_and_removes_a_preview_and_the_previews_go_with_the_website(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->putJson("/api/v1/websites/{$website->id}/deploy", ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main'])->assertOk();
        $this->postJson("/api/v1/websites/{$website->id}/previews", ['number' => 12, 'branch' => 'feature/x'])->assertJsonValidationErrors('number');
        $this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true, 'domain' => 'preview.acme.example'])->assertOk();

        $answer = $this->postJson("/api/v1/websites/{$website->id}/previews", ['number' => 12, 'branch' => 'feature/x', 'title' => 'Try the new menu'])
            ->assertAccepted()->assertJsonPath('status', 'started')->assertJsonPath('preview.state', 'creating')->assertJsonPath('preview.name', 'pr-12.preview.acme.example')->json();
        $site = Website::findOrFail($answer['preview']['websiteId']);
        $this->postJson("/api/v1/websites/{$website->id}/previews", ['number' => 13, 'branch' => '../x'])->assertJsonValidationErrors('branch');
        $this->finish(AgentJob::where(['website_id' => $site->id, 'action' => AgentAction::CreateWebsite])->firstOrFail(), JobState::Succeeded);
        $this->assertSame('manual', Release::where('website_id', $site->id)->value('trigger'));

        $this->deleteJson("/api/v1/websites/{$website->id}/previews/12")->assertAccepted()->assertJsonPath('job.action', 'DeleteWebsite');
        $this->deleteJson("/api/v1/websites/{$website->id}/previews/99")->assertNotFound();

        // The removal of the website removes its previews too.
        $this->postJson("/api/v1/websites/{$website->id}/previews", ['number' => 14, 'branch' => 'feature/y'])->assertAccepted();
        $other = Preview::where('number', 14)->value('preview_website_id');
        $this->deleteJson("/api/v1/websites/{$website->id}")->assertAccepted();
        $this->assertTrue(AgentJob::where(['website_id' => $other, 'action' => AgentAction::DeleteWebsite])->exists());
    }

    public function test_a_disconnect_removes_the_previews(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = $this->previews($website);
        $this->app['auth']->forgetGuards();
        $site = $this->hook($url, $this->github('opened'), self::GITHUB)->assertAccepted()->json('previewWebsiteId');

        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->deleteJson("/api/v1/websites/{$website->id}/deploy")->assertNoContent();
        $this->assertTrue(AgentJob::where(['website_id' => $site, 'action' => AgentAction::DeleteWebsite])->exists());
    }
}
