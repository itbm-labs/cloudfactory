<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\DomainKind;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\TeamRole;
use App\Models\AgentJob;
use App\Models\CronJob;
use App\Models\Customer;
use App\Models\Domain;
use App\Models\Preview;
use App\Models\ServerGroup;
use App\Models\Setting;
use App\Models\Snapshot;
use App\Models\Website;
use App\Models\WebsiteApp;
use App\Models\WordPressSite;
use App\Services\JobOutcome;
use App\Services\WebsiteAccess;
use App\Services\WebsiteRemoval;
use App\Services\WebsiteStatic;
use App\Services\WordPress;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/** The clone of a website: a new live website with a new domain and a copy of the source. */
class WebsiteCloneTest extends TestCase
{
    private function finish(AgentJob $job, JobState $state, array $result = [], ?string $error = null): void
    {
        app(JobOutcome::class)->started($job);
        app(JobOutcome::class)->finish($job, $state, $error, $result);
    }

    /** A website with a MariaDB database, a variable and two cron jobs, and its owner. */
    private function source(): Website
    {
        $server = $this->server(['agent_features' => [WordPress::FEATURE, WordPress::CLONE_FEATURE]]);
        $website = $this->website($this->customer(), $server, $this->image(), 'acme.example', [
            'unix_user' => 'acme_x7k2', 'application' => 'Shop', 'environment' => ['APP_KEY' => 'acme-key'],
            'sftp_enabled' => true, 'sftp_keys' => ['ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGtQx2bS8ZJ4Wm1bZ7zO0Zr3wq8yXc2v1q9w8mL3h4kP owner@laptop'],
        ]);
        $website->domains()->create(['name' => 'www.acme.example', 'kind' => DomainKind::Alias, 'verification_token' => 'cf-test', 'verified_at' => now()]);
        $website->databases()->create(['engine' => 'mariadb', 'name' => 'acme_x7k2_shop', 'database_server_id' => $this->databaseServerOf($website)->id]);
        CronJob::create(['website_id' => $website->id, 'schedule' => '*/5 * * * *', 'command' => 'php artisan schedule:run', 'enabled' => true]);
        CronJob::create(['website_id' => $website->id, 'schedule' => '0 3 * * *', 'command' => 'php artisan newsletter:send', 'enabled' => false, 'last_exit_code' => 0, 'last_output' => 'Sent.']);
        $this->actingWith($this->user(Role::Owner, $website->customer));

        return $website;
    }

    /** A WordPress site in the website, with automatic updates on. */
    private function withWordPress(Website $website): WordPressSite
    {
        $database = $website->databases()->create(['engine' => 'mariadb', 'name' => $website->unix_user.'_wp', 'database_server_id' => $website->databases()->value('database_server_id')]);

        return $website->wordpress()->create(['status' => WordPressSite::READY, 'database_id' => $database->id, 'version' => '6.8.1', 'site_url' => 'https://www.acme.example',
            'auto_update_core' => 'all', 'auto_update_plugins' => true, 'auto_update_themes' => true]);
    }

    public function test_a_clone_is_a_new_live_website_with_a_copy_of_the_source(): void
    {
        $source = $this->source();
        // Only the users of the panel open the source, and its visitors get a static copy.
        $source->update(['edge' => ['access' => WebsiteAccess::change($source, true), 'static' => ['serving' => true, 'publishedAt' => '2026-12-01T10:00:00+00:00', 'files' => 12]]]);

        $response = $this->postJson("/api/v1/websites/{$source->id}/clone", ['name' => 'shop.example'])->assertAccepted()
            ->assertJsonPath('website.name', 'shop.example')->assertJsonPath('website.clonedFrom', $source->id)->assertJsonPath('website.stagingOf', null)
            ->assertJsonPath('job.title', 'Clone acme.example to shop.example')->assertJsonMissingPath('wordpress');
        $clone = Website::findOrFail($response->json('website.id'));
        $prefix = $clone->unix_user.'_';
        // The clone keeps the settings of its source, and gets no SFTP access and only its own domain.
        $this->assertSame([$source->id, null, 'Shop', ['APP_KEY' => 'acme-key'], $source->plan_id, $source->server_id, false, null],
            [$clone->cloned_from, $clone->staging_of, $clone->application, $clone->environment, $clone->plan_id, $clone->server_id, (bool) $clone->sftp_enabled, $clone->sftp_keys]);
        $this->assertSame(['shop.example'], $clone->domains()->pluck('name')->all());
        // The clone gets its own key of the panel-only mode. The static copy in its files has the
        // links of the source, so its visitors get WordPress.
        $this->assertSame([true, false, null], [WebsiteAccess::of($clone)['panelOnly'], WebsiteStatic::of($clone)['serving'], WebsiteStatic::of($clone)['publishedAt']]);
        $this->assertNotSame(Crypt::decryptString(WebsiteAccess::of($source)['key']), Crypt::decryptString(WebsiteAccess::of($clone)['key']));
        // The cron jobs of the clone are off.
        $this->assertSame([['*/5 * * * *', 'php artisan schedule:run', false, null], ['0 3 * * *', 'php artisan newsletter:send', false, null]],
            $clone->cronJobs()->get()->map(fn (CronJob $c) => [$c->schedule, $c->command, $c->enabled, $c->last_output])->all());
        $this->assertSame([true, false], $source->cronJobs()->pluck('enabled')->all());
        // The agent copies the files and the database of the source to the clone.
        $job = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame([$source->id, 'acme_x7k2'], [$job->payload['copyFrom'], $job->payload['copyFromUnixUser']]);
        $this->assertSame([['engine' => 'mariadb', 'from' => 'acme_x7k2_shop', 'to' => $prefix.'shop']], array_map(fn (array $c) => array_intersect_key($c, array_flip(['engine', 'from', 'to'])), $job->payload['copyDatabases']));
        // As for a new website, the edge proxy serves a new domain after the owner proves control of it.
        $this->assertSame([], $job->payload['website']['domains']);
        $this->assertFalse($clone->domains()->first()->verified());
        $response->assertJsonPath('databaseCredentials.0.user', $prefix.'app')->assertJsonPath('databaseCredentials.0.databases', [$prefix.'shop']);
        // The plugin event "website.created" of the audit entry gives the name of the new website.
        $this->assertDatabaseHas('audit_entries', ['action' => 'Cloned website', 'target' => 'shop.example']);

        // A clone with no WordPress site needs no more jobs.
        $this->finish($job, JobState::Succeeded);
        $this->assertFalse(AgentJob::where('action', AgentAction::StageWordPress)->exists());
        $this->getJson("/api/v1/websites/{$clone->id}")->assertOk()->assertJsonPath('data.clonedFrom', $source->id);
    }

    public function test_a_clone_of_wordpress_gets_its_own_address_and_keeps_its_automatic_updates(): void
    {
        $source = $this->source();
        $this->withWordPress($source);

        $response = $this->postJson("/api/v1/websites/{$source->id}/clone", ['name' => 'shop.example'])->assertAccepted();
        $clone = Website::findOrFail($response->json('website.id'));
        $to = $clone->unix_user.'_';
        $response->assertJsonPath('wordpress', ['database' => $to.'wp', 'user' => $to.'app']);
        $site = $clone->wordpress;
        $this->assertSame([WordPressSite::COPYING, 'all', true, true], [$site->status, $site->auto_update_core, $site->auto_update_plugins, $site->auto_update_themes]);

        // When the clone runs, the agent replaces the addresses of the source. It does not hide the clone from search engines.
        $this->finish(AgentJob::findOrFail($response->json('job.id')), JobState::Succeeded);
        $stage = AgentJob::where('action', AgentAction::StageWordPress)->latest('id')->firstOrFail();
        $this->assertSame(['websiteId' => $clone->id, 'url' => 'https://shop.example', 'fromUrls' => ['https://www.acme.example', 'https://acme.example'], 'clone' => true], $stage->payload);
        $this->assertSame([WordPress::CLONE_STEPS, 'Set up WordPress on the clone shop.example'], [$stage->steps, $stage->title]);
        $this->finish($stage, JobState::Succeeded, ['wordpress' => ['version' => '6.8.1', 'siteUrl' => 'https://shop.example', 'plugins' => [], 'themes' => []]]);
        $this->getJson("/api/v1/websites/{$clone->id}/wordpress")->assertJsonPath('wordpress.status', 'ready')->assertJsonPath('wordpress.adminUrl', 'https://shop.example/wp-admin/');
        $this->assertSame('https://www.acme.example', $source->wordpress->fresh()->site_url);
    }

    public function test_a_staging_copy_also_gets_the_cron_jobs_turned_off(): void
    {
        $source = $this->source();

        $copy = Website::findOrFail($this->postJson("/api/v1/websites/{$source->id}/staging")->assertAccepted()->json('website.id'));
        $this->assertSame([false, false], $copy->cronJobs()->pluck('enabled')->all());
        $this->assertNull($copy->cloned_from);
    }

    public function test_the_panel_refuses_a_clone_that_it_cannot_make(): void
    {
        $source = $this->source();
        $url = "/api/v1/websites/{$source->id}/clone";

        $this->postJson($url, [])->assertJsonValidationErrors('name');
        $this->postJson($url, ['name' => 'Not a domain'])->assertJsonValidationErrors('name');
        $this->postJson($url, ['name' => 'acme.example'])->assertJsonValidationErrors('name');
        $this->postJson($url, ['name' => 'www.acme.example'])->assertJsonValidationErrors(['name' => 'This domain is in use.']);
        // The answer has the passwords of the database copies.
        $this->actingWith($this->user(Role::Owner, $source->customer), ['websites:write']);
        $this->postJson($url, ['name' => 'shop.example'])->assertForbidden()
            ->assertJsonPath('message', 'This website has databases. A clone needs a token with the scope databases:write.');
        $owner = $this->actingWith($this->user(Role::Owner, $source->customer));
        // A team member with a list of websites cannot add websites.
        $member = $this->user(Role::Owner, $source->customer);
        $member->forceFill(['team_role' => TeamRole::Collaborator, 'limited_websites' => true])->save();
        $member->websites()->sync([$source->id]);
        $this->actingWith($member);
        $this->postJson($url, ['name' => 'shop.example'])->assertForbidden();
        $this->actingWith($owner);

        // The clone is a new website on the server of its source.
        $source->server->update(['accepts_websites' => false]);
        $this->postJson($url, ['name' => 'shop.example'])->assertJsonValidationErrors(['website' => 'does not accept new websites now. Ask an administrator to clone the website.']);
        $source->server->update(['accepts_websites' => true]);
        $source->customer->plan->update(['websites' => 1]);
        $this->postJson($url, ['name' => 'shop.example'])->assertJsonValidationErrors('name');
        $source->customer->plan->update(['websites' => 10]);

        foreach ([
            'is a staging copy' => fn () => $source->update(['staging_of' => $source->id]),
            'failed' => fn () => $source->update(['status' => 'failed']),
            'only a website with a domain' => fn () => $source->update(['kind' => Website::WORKER]),
            'is a preview' => fn () => Preview::create(['website_id' => $source->id, 'preview_website_id' => $source->id, 'number' => 7, 'branch' => 'feature']),
            'an app website' => fn () => WebsiteApp::create(['website_id' => $source->id, 'slug' => 'joomla', 'name' => 'Joomla', 'pack_version' => '1.0.0', 'app_version' => '6.2.1', 'manifest_sha256' => str_repeat('0', 64),
                'runtime' => 'frankenphp', 'engine' => 'mariadb', 'status' => WebsiteApp::READY, 'cron' => [], 'backup' => [], 'restore' => [], 'secrets' => ['secret' => '', 'named' => []]]),
            'on a different server' => fn () => $source->databases()->first()->databaseServer->update(['server_id' => $this->server()->id]),
        ] as $reason => $change) {
            $before = $source->fresh()->getAttributes();
            $change();
            $this->assertStringContainsString($reason, $this->postJson($url, ['name' => 'shop.example'])->assertUnprocessable()->json('errors.website.0'));
            Website::whereKey($source->id)->update(array_intersect_key($before, array_flip(['staging_of', 'status', 'kind'])));
            Preview::query()->delete();
            WebsiteApp::query()->delete();
            $source->databases()->first()->databaseServer->update(['server_id' => $source->server_id]);
        }
        $this->assertSame(1, Website::count());

        // An administrator can clone a website of a server that does not accept new websites.
        $source->server->update(['accepts_websites' => false]);
        $this->actingWith($this->user());
        $this->postJson($url, ['name' => 'shop.example'])->assertAccepted();
    }

    public function test_the_agent_must_know_the_clone_of_a_wordpress_site(): void
    {
        $source = $this->source();
        $this->withWordPress($source);
        // An agent with no function "wordpress-clone" hides each copy from search engines.
        $source->server->update(['agent_features' => [WordPress::FEATURE]]);

        $this->postJson("/api/v1/websites/{$source->id}/clone", ['name' => 'shop.example'])
            ->assertJsonValidationErrors(['website' => 'cannot clone a WordPress site yet. Update the agent of the server, then try again.']);
        $this->assertSame(1, Website::count());
    }

    public function test_a_clone_gets_the_plan_and_the_limits_that_the_user_can_give(): void
    {
        $source = $this->source();
        $customerPlan = $source->customer->plan;
        $big = $this->plan(['name' => 'Enterprise', 'php_extensions' => ['opcache', 'intl', 'gd', 'zip', 'redis', 'imagick']]);
        $own = ['vcpus' => 16, 'memoryBytes' => 32 * 1024 ** 3, 'diskBytes' => 200 * 1024 ** 3, 'diskIoBytesPerSecond' => 500 * 1024 ** 2, 'processes' => 1000];
        $source->update(['plan_id' => $big->id, 'limits' => $own, 'extensions' => ['opcache', 'imagick']]);

        // Only an administrator or the reseller gives a different plan, and only an
        // administrator gives limits. The clone of the owner gets the plan of the customer.
        $clone = Website::findOrFail($this->postJson("/api/v1/websites/{$source->id}/clone", ['name' => 'shop.example'])->assertAccepted()->json('website.id'));
        $this->assertSame([$customerPlan->id, $customerPlan->limits, ['opcache']], [$clone->plan_id, $clone->limits, $clone->extensions]);

        $this->actingWith($this->user());
        $clone = Website::findOrFail($this->postJson("/api/v1/websites/{$source->id}/clone", ['name' => 'shop2.example'])->assertAccepted()->json('website.id'));
        $this->assertSame([$big->id, $own, ['opcache', 'imagick']], [$clone->plan_id, $clone->limits, $clone->extensions]);
    }

    public function test_the_source_stays_while_the_panel_copies_it(): void
    {
        $source = $this->source();
        $job = AgentJob::findOrFail($this->postJson("/api/v1/websites/{$source->id}/clone", ['name' => 'shop.example'])->assertAccepted()->json('job.id'));

        // The job reads the files and the databases of the source.
        $this->deleteJson("/api/v1/websites/{$source->id}")
            ->assertJsonValidationErrors(['website' => 'The panel makes a staging copy or a clone of this website now. Wait until it is complete.']);
        $owner = auth()->user();
        $this->actingWith($this->user(Role::Administrator));
        $this->postJson("/api/v1/websites/{$source->id}/transfer", ['customerId' => $this->customer()->id])
            ->assertJsonValidationErrors(['website' => 'The panel makes a staging copy or a clone of the website acme.example now. Wait until it is complete.']);
        $this->actingWith($owner);
        $this->finish($job, JobState::Succeeded);
        $this->deleteJson("/api/v1/websites/{$source->id}")->assertAccepted();
        // The clone stays when its source goes.
        $this->assertSame($source->id, Website::findOrFail($job->website_id)->cloned_from);
    }

    public function test_the_panel_copies_only_a_website_that_is_ready(): void
    {
        $source = $this->source();
        $site = $this->withWordPress($source);
        $refused = function (string $reason) use ($source) {
            foreach (['clone' => ['name' => 'shop.example'], 'staging' => []] as $action => $body) {
                $this->assertStringContainsString($reason, $this->postJson("/api/v1/websites/{$source->id}/{$action}", $body)->assertUnprocessable()->json('errors.website.0'));
            }
        };

        // The job of the copy reads the files and the databases of the source.
        $source->update(['status' => 'starting']);
        $refused('This website is not ready. Wait until it runs');
        $source->update(['status' => 'running', 'copy_pending' => true]);
        $refused('This website is not ready. Wait until it runs');
        $source->update(['copy_pending' => false]);
        $site->update(['status' => WordPressSite::COPYING]);
        $refused('WordPress in this website is not ready.');
        $site->update(['status' => WordPressSite::READY]);
        // An update keeps the status "ready" while it changes the files and the database.
        $update = AgentJob::create(['server_id' => $source->server_id, 'website_id' => $source->id, 'customer_id' => $source->customer_id, 'action' => AgentAction::UpdateWordPress, 'title' => 'Update WordPress',
            'payload' => [], 'steps' => AgentAction::UpdateWordPress->steps(), 'step' => 0, 'state' => JobState::Queued]);
        $refused('WordPress in this website is not ready.');
        $update->update(['state' => JobState::Succeeded]);
        $backup = AgentJob::create(['server_id' => $source->server_id, 'website_id' => $source->id, 'customer_id' => $source->customer_id, 'action' => AgentAction::Backup, 'title' => 'Last backup',
            'payload' => [WebsiteRemoval::AFTER_BACKUP => true], 'steps' => AgentAction::Backup->steps(), 'step' => 0, 'state' => JobState::Running]);
        $refused('The panel removes this website now.');
        $backup->update(['state' => JobState::Succeeded]);
        // A preview goes when its pull request closes.
        $preview = Preview::create(['website_id' => $source->id, 'preview_website_id' => $source->id, 'number' => 7, 'branch' => 'feature']);
        $refused('This website is a preview of a pull request.');
        $preview->delete();
        $this->assertSame(1, Website::count());
        $this->postJson("/api/v1/websites/{$source->id}/clone", ['name' => 'shop.example'])->assertAccepted();
        // While the job of the clone reads the source, the WordPress tools of the source wait.
        $this->postJson("/api/v1/websites/{$source->id}/wordpress/check")->assertStatus(409)
            ->assertJsonPath('message', 'The panel makes a staging copy or a clone of this website now. Wait until it is complete.');
    }

    public function test_wp_cli_and_the_automatic_updates_of_the_source_wait_for_the_copy(): void
    {
        $source = $this->source();
        $site = $this->withWordPress($source);
        $source->server->update(['maintenance_window' => '02:00-05:00']);
        Carbon::setTestNow('2026-11-22 03:00:00');
        $job = AgentJob::findOrFail($this->postJson("/api/v1/websites/{$source->id}/clone", ['name' => 'shop.example'])->assertAccepted()->json('job.id'));
        $checks = fn () => AgentJob::where('website_id', $source->id)->where('action', AgentAction::CheckWordPress->value);

        // A WP-CLI command and an update can change the files and the database.
        $this->postJson("/api/v1/websites/{$source->id}/wordpress/cli", ['args' => ['plugin', 'list']])->assertStatus(409)
            ->assertJsonPath('message', 'The panel makes a staging copy or a clone of this website now. Wait until it is complete.');
        $this->artisan('cloudfactory:wordpress-updates')->assertSuccessful();
        $this->assertFalse($checks()->exists());
        $this->finish($job, JobState::Succeeded);
        $this->artisan('cloudfactory:wordpress-updates')->assertSuccessful();
        $check = $checks()->sole();

        // A copy that starts while the check runs: the update waits for a later check.
        $copy = $this->website($source->customer, $source->server, $source->image, 'shop2.example', ['cloned_from' => $source->id, 'copy_pending' => true]);
        AgentJob::create(['server_id' => $source->server_id, 'website_id' => $copy->id, 'customer_id' => $source->customer_id, 'action' => AgentAction::CreateWebsite, 'title' => 'Create website shop2.example',
            'payload' => [], 'steps' => AgentAction::CreateWebsite->steps(), 'step' => 0, 'state' => JobState::Running]);
        $this->finish($check, JobState::Succeeded, ['wordpress' => ['version' => '6.8.1', 'coreMinor' => '6.8.3', 'siteUrl' => 'https://www.acme.example', 'databaseName' => $source->unix_user.'_wp',
            'plugins' => [['name' => 'akismet', 'title' => 'Akismet Anti-spam', 'status' => 'active', 'version' => '5.3', 'update' => '5.4']], 'themes' => [], 'checkedAt' => '2026-11-22T03:05:00Z']]);
        $this->assertFalse(AgentJob::where('website_id', $source->id)->where('action', AgentAction::UpdateWordPress->value)->exists());
        $this->assertNull($site->fresh()->auto_checked_at);
        Carbon::setTestNow();
    }

    public function test_a_restore_and_a_copy_of_the_source_do_not_run_together(): void
    {
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => 's3:s3.example.com/bucket']);
        $source = $this->source();
        $snapshot = Snapshot::create(['website_id' => $source->id, 'kind' => 'manual', 'restic_id' => 'abc12345', 'databases' => []]);
        $restore = fn () => $this->postJson("/api/v1/websites/{$source->id}/snapshots/{$snapshot->id}/restore", ['scope' => 'file', 'item' => '/public/index.php']);
        $job = AgentJob::findOrFail($this->postJson("/api/v1/websites/{$source->id}/clone", ['name' => 'shop.example'])->assertAccepted()->json('job.id'));

        // Both jobs use the files and the databases of the source.
        $restore()->assertJsonValidationErrors(['website' => 'The panel makes a staging copy or a clone of this website now. Wait until it is complete.']);
        $this->finish($job, JobState::Succeeded);
        $restore()->assertAccepted();
        $this->postJson("/api/v1/websites/{$source->id}/clone", ['name' => 'shop2.example'])
            ->assertJsonValidationErrors(['website' => 'A restore of this website is in progress. Wait until it is complete, then make the clone.']);
    }

    public function test_a_clone_on_a_different_plan_must_fit_its_plan(): void
    {
        $source = $this->source();
        $group = ServerGroup::create(['name' => 'Premium', 'reserved' => true]);
        $premium = $this->plan(['name' => 'Premium', 'server_group_id' => $group->id]);
        $source->server->update(['server_group_id' => $group->id]);
        $source->update(['plan_id' => $premium->id]);
        $url = "/api/v1/websites/{$source->id}/clone";

        // The clone of the owner gets the plan of the customer, which cannot use the servers of
        // a reserved group.
        $this->postJson($url, ['name' => 'shop.example'])
            ->assertJsonValidationErrors(['website' => 'The plan of the clone cannot have websites on the server of this website. Ask an administrator to make the clone.']);
        $source->server->update(['server_group_id' => null]);
        // The files of the source must fit in the disk limit of that plan.
        $source->update(['usage' => ['diskBytes' => 30 * 1024 ** 3]]);
        $this->postJson($url, ['name' => 'shop.example'])
            ->assertJsonValidationErrors(['website' => 'The files of this website use 30.0 GB, and the plan of the clone gives a website 20.0 GB. Ask an administrator to make the clone.']);
        $this->assertSame(1, Website::count());

        // An administrator gives the clone the plan and the limits of the source.
        $source->server->update(['server_group_id' => $group->id]);
        $this->actingWith($this->user());
        $this->postJson($url, ['name' => 'shop.example'])->assertAccepted()->assertJsonPath('website.planId', $premium->id);
    }

    public function test_a_clone_takes_a_domain_that_the_customer_proves_as_a_new_website_does(): void
    {
        $source = $this->source();
        $other = $this->website($this->customer(null, ['name' => 'Other Ltd', 'email' => 'it@other.example']), $source->server, $source->image, 'shop.example');
        $txt = [];
        $policy = $this->fakeTxt($txt);
        $url = "/api/v1/websites/{$source->id}/clone";
        $this->assertStringContainsString('_cloudfactory-challenge.shop.example', $this->postJson($url, ['name' => 'shop.example'])->assertUnprocessable()->json('errors.name.0'));

        $txt['_cloudfactory-challenge.shop.example'] = [$policy->claimToken($source->customer_id, 'shop.example')];
        $clone = Website::findOrFail($this->postJson($url, ['name' => 'shop.example'])->assertAccepted()->json('website.id'));
        $this->assertSame([$clone->id], Domain::where('name', 'shop.example')->pluck('website_id')->all());
        $this->assertStringEndsWith('.invalid', $other->fresh()->name);
    }

    public function test_a_clone_that_the_panel_could_not_make_cannot_be_made_again(): void
    {
        $source = $this->source();

        $response = $this->postJson("/api/v1/websites/{$source->id}/clone", ['name' => 'shop.example'])->assertAccepted();
        $this->finish(AgentJob::findOrFail($response->json('job.id')), JobState::Failed, [], 'Create Unix user: tar: no space');
        $this->getJson("/api/v1/websites/{$response->json('website.id')}")->assertJsonPath('data.copyFailed', true);
        $this->postJson("/api/v1/websites/{$response->json('website.id')}/retry")
            ->assertJsonValidationErrors(['website' => 'The panel could not make this clone. Delete it, and clone the website again.']);
    }

    public function test_a_clone_that_the_panel_made_is_a_usual_website(): void
    {
        $source = $this->source();
        $response = $this->postJson("/api/v1/websites/{$source->id}/clone", ['name' => 'shop.example'])->assertAccepted();
        $this->finish(AgentJob::findOrFail($response->json('job.id')), JobState::Succeeded);
        $clone = Website::findOrFail($response->json('website.id'));

        // A later failure does not make the clone a copy that the panel could not make.
        $clone->update(['status' => 'failed']);
        $this->getJson("/api/v1/websites/{$clone->id}")->assertJsonPath('data.copyFailed', false);
        $this->postJson("/api/v1/websites/{$clone->id}/retry")->assertAccepted();
        // That job does not read the source, so the source can go.
        $this->deleteJson("/api/v1/websites/{$source->id}")->assertAccepted();
    }

    public function test_a_preview_of_a_clone_is_not_a_clone(): void
    {
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        $source = $this->website($this->customer(), $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]), $this->image());
        $clone = $this->website($source->customer, $source->server, $source->image, 'shop.example', ['cloned_from' => $source->id]);
        $this->actingWith($this->user(Role::Owner, $clone->customer));
        $this->putJson("/api/v1/websites/{$clone->id}/deploy", ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main'])->assertOk();
        $this->putJson("/api/v1/websites/{$clone->id}/previews", ['enabled' => true, 'domain' => 'preview.shop.example'])->assertOk();

        $answer = $this->postJson("/api/v1/websites/{$clone->id}/previews", ['number' => 12, 'branch' => 'feature/x'])->assertAccepted()->json();
        $this->assertNull(Website::findOrFail($answer['preview']['websiteId'])->cloned_from);
    }
}
