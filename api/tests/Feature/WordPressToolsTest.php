<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\Website;
use App\Models\WordPressCommand;
use App\Models\WordPressSite;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use App\Services\WebsiteSecurity;
use App\Services\WordPress;
use Tests\TestCase;

/** The WordPress tools: plugins, themes, users, sign-in links, the debug mode and the wp-admin allow list. */
class WordPressToolsTest extends TestCase
{
    private const SAFE = ['--skip-plugins', '--skip-themes'];

    private const PLUGINS = [
        ['name' => 'akismet', 'title' => 'Akismet Anti-spam', 'status' => 'active', 'version' => '5.3', 'update' => null],
        ['name' => 'hello', 'title' => 'Hello Dolly', 'status' => 'inactive', 'version' => '1.7.2', 'update' => null],
        ['name' => 'cloudfactory-sign-in', 'title' => 'Cloudfactory sign-in links', 'status' => 'must-use', 'version' => '', 'update' => null],
    ];

    private const THEMES = [
        ['name' => 'twentytwentyfive', 'title' => 'Twenty Twenty-Five', 'status' => 'active', 'version' => '1.2', 'update' => null],
        ['name' => 'astra', 'title' => 'Astra', 'status' => 'inactive', 'version' => '4.11.13', 'update' => null],
    ];

    /** A child theme that is active, and its parent theme. */
    private const CHILD_THEMES = [
        ['name' => 'astra-child', 'title' => 'Astra Child', 'status' => 'active', 'version' => '1.0', 'update' => null],
        ['name' => 'astra', 'title' => 'Astra', 'status' => 'parent', 'version' => '4.11.13', 'update' => null],
    ];

    private const USERS = [
        ['id' => 1, 'login' => 'jane', 'email' => 'jane@acme.example', 'displayName' => 'Jane', 'roles' => ['administrator']],
        ['id' => 3, 'login' => 'max', 'email' => 'max@acme.example', 'displayName' => 'Max', 'roles' => ['editor']],
    ];

    /** A website with a WordPress site that is ready. */
    private function wordpress(array $site = []): Website
    {
        $server = $this->server(['agent_features' => [WordPress::FEATURE]]);
        $website = $this->website($this->customer(), $server, $this->image(), 'acme.example', ['unix_user' => 'acme_x7k2']);
        $website->wordpress()->create($site + ['status' => WordPressSite::READY, 'version' => '6.8.1', 'plugins' => self::PLUGINS, 'themes' => self::THEMES,
            'site_url' => 'https://acme.example', 'admin_user' => 'jane']);
        $this->actingWith($this->user(Role::Owner, $website->customer));

        return $website;
    }

    private function finish(AgentJob $job, JobState $state, array $result = [], ?string $error = null): void
    {
        app(JobOutcome::class)->started($job);
        app(JobOutcome::class)->finish($job, $state, $error, $result);
    }

    private function job(string $id): AgentJob
    {
        return AgentJob::findOrFail($id);
    }

    public function test_a_plugin_installs_from_wordpress_org_with_the_check_that_wordpress_loads(): void
    {
        $website = $this->wordpress();
        $url = "/api/v1/websites/{$website->id}/wordpress/plugins";

        $response = $this->postJson($url, ['source' => 'contact-form-7', 'activate' => true])->assertAccepted()
            ->assertJsonPath('job.action', 'ConfigureWordPress')->assertJsonPath('job.title', 'Install the WordPress plugin contact-form-7');
        $job = $this->job($response->json('job.id'));
        $this->assertSame([['args' => ['plugin', 'install', 'contact-form-7', '--activate']]], $job->payload['steps']);
        $this->assertTrue($job->payload['checkLoads']);
        $this->assertSame([['args' => ['plugin', 'deactivate', 'contact-form-7', ...self::SAFE]]], $job->payload['undo']);
        $this->assertTrue($job->payload['checkLoads']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Installed WordPress plugin', 'target' => 'acme.example: contact-form-7']);
        $this->assertSame('wp plugin install contact-form-7 --activate', WordPressCommand::where('agent_job_id', $job->id)->value('command'));

        $plugins = [...self::PLUGINS, ['name' => 'contact-form-7', 'title' => 'Contact Form 7', 'status' => 'active', 'version' => '6.1.2']];
        $this->finish($job, JobState::Succeeded, ['output' => "$ wp plugin install\nSuccess: Installed 1 of 1 plugins.", 'failed' => [],
            'wordpress' => ['version' => '6.8.1', 'plugins' => $plugins, 'themes' => self::THEMES, 'users' => self::USERS, 'debug' => false]]);
        $this->getJson("/api/v1/websites/{$website->id}/wordpress")->assertOk()
            ->assertJsonPath('wordpress.plugins.3.name', 'contact-form-7')->assertJsonPath('wordpress.debug', false);
        $this->getJson("/api/v1/websites/{$website->id}/wordpress/commands")->assertOk()
            ->assertJsonPath('data.0.status', 'done')->assertJsonPath('data.0.exitCode', 0)->assertJsonPath('data.0.output', "$ wp plugin install\nSuccess: Installed 1 of 1 plugins.");
        $this->getJson("/api/v1/websites/{$website->id}/wordpress/users")->assertOk()->assertJsonPath('data.1.login', 'max');

        // A plugin from an address installs inactive.
        $response = $this->postJson($url, ['source' => 'https://downloads.example.com/my-plugin.zip?v=2'])->assertAccepted()
            ->assertJsonPath('job.title', 'Install the WordPress plugin my-plugin.zip');
        $this->assertSame([['args' => ['plugin', 'install', 'https://downloads.example.com/my-plugin.zip?v=2']]], $this->job($response->json('job.id'))->payload['steps']);
        $this->assertArrayNotHasKey('checkLoads', $this->job($response->json('job.id'))->payload);
    }

    public function test_the_panel_refuses_an_install_that_cannot_work(): void
    {
        $website = $this->wordpress();
        $url = "/api/v1/websites/{$website->id}/wordpress/plugins";

        foreach (['', '-x', '../x', 'http://downloads.example.com/a.zip', 'https://user:pw@downloads.example.com/a.zip', 'https://downloads.example.com/a b.zip'] as $bad) {
            $this->postJson($url, ['source' => $bad])->assertJsonValidationErrors('source');
        }
        $this->postJson($url, ['source' => 'akismet'])->assertJsonValidationErrors('source');
        $this->postJson($url, ['source' => 'https://downloads.example.com/a.zip', 'activate' => true])->assertJsonValidationErrors('activate');
        // One WordPress job at a time.
        app(JobDispatcher::class)->dispatch($website->server, AgentAction::UpdateWordPress, ['websiteId' => $website->id], 'Update', $website);
        $this->postJson($url, ['source' => 'wordfence'])->assertStatus(409);
    }

    public function test_plugins_and_themes_activate_deactivate_and_delete(): void
    {
        $website = $this->wordpress();
        $base = "/api/v1/websites/{$website->id}/wordpress";
        $steps = function (string $method, string $path, array $body = []) use ($base) {
            $job = $this->job($this->json($method, $base.$path, $body)->assertAccepted()->json('job.id'));
            $this->finish($job, JobState::Succeeded, ['output' => '', 'failed' => []]);

            return $job->payload;
        };

        $p = $steps('PATCH', '/plugins/hello', ['active' => true]);
        $this->assertSame([['args' => ['plugin', 'activate', 'hello']]], $p['steps']);
        $this->assertSame([['args' => ['plugin', 'deactivate', 'hello', ...self::SAFE]]], $p['undo']);
        // The deactivation code of the plugin runs when the plugin loads. When it does not load,
        // the second command deactivates it with no plugins.
        $deactivate = [['args' => ['plugin', 'deactivate', 'akismet'], 'optional' => true], ['args' => ['plugin', 'deactivate', 'akismet', ...self::SAFE]]];
        $p = $steps('PATCH', '/plugins/akismet', ['active' => false]);
        $this->assertSame($deactivate, $p['steps']);
        $this->assertArrayNotHasKey('checkLoads', $p);
        $p = $steps('DELETE', '/plugins/hello');
        $this->assertSame([['args' => ['plugin', 'uninstall', 'hello', '--deactivate', ...self::SAFE]]], $p['steps']);
        $website->wordpress->update(['plugins' => self::PLUGINS]);
        $p = $steps('DELETE', '/plugins/akismet');
        $this->assertSame([...$deactivate, ['args' => ['plugin', 'uninstall', 'akismet', '--deactivate', ...self::SAFE]]], $p['steps']);
        // The agent activates the theme that was active just before the change when WordPress
        // does not load with the new theme.
        $website->wordpress->update(['plugins' => self::PLUGINS]);
        $p = $steps('PATCH', '/themes/astra', ['active' => true]);
        $this->assertSame([['args' => ['theme', 'activate', 'astra']]], $p['steps']);
        $this->assertSame('astra', $p['activatesTheme']);
        $this->assertTrue($p['checkLoads']);
        $this->assertArrayNotHasKey('undo', $p);
        $p = $steps('DELETE', '/themes/astra');
        $this->assertSame([['args' => ['theme', 'delete', 'astra', ...self::SAFE]]], $p['steps']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Deleted WordPress theme', 'target' => 'acme.example: astra']);

        $this->patchJson("{$base}/plugins/akismet", ['active' => true])->assertJsonValidationErrors('active');
        $this->patchJson("{$base}/themes/twentytwentyfive", ['active' => false])->assertJsonValidationErrors('active');
        $this->deleteJson("{$base}/themes/twentytwentyfive")->assertJsonValidationErrors('name');
        $this->deleteJson("{$base}/plugins/cloudfactory-sign-in")->assertJsonValidationErrors('name');
        $this->patchJson("{$base}/plugins/unknown", ['active' => true])->assertJsonValidationErrors('name');
    }

    public function test_the_parent_of_the_active_child_theme_can_be_activated_but_not_deleted(): void
    {
        $website = $this->wordpress(['themes' => self::CHILD_THEMES]);
        $base = "/api/v1/websites/{$website->id}/wordpress/themes";

        $this->deleteJson("{$base}/astra")->assertJsonValidationErrors('name');
        $job = $this->job($this->patchJson("{$base}/astra", ['active' => true])->assertAccepted()->json('job.id'));
        $this->assertSame([['args' => ['theme', 'activate', 'astra']]], $job->payload['steps']);
        $this->finish($job, JobState::Succeeded, ['output' => '', 'failed' => []]);
        $this->patchJson("{$base}/astra-child", ['active' => true])->assertJsonValidationErrors('active');
    }

    public function test_a_theme_in_a_subdirectory_has_a_slash_in_its_name(): void
    {
        $website = $this->wordpress(['themes' => [
            ['name' => 'twentytwentyfive', 'title' => 'Twenty Twenty-Five', 'status' => 'active', 'version' => '1.3', 'update' => null],
            ['name' => 'agency/client', 'title' => 'Client', 'status' => 'inactive', 'version' => '1.0', 'update' => null],
        ]]);
        $base = "/api/v1/websites/{$website->id}/wordpress/themes";

        // The panel and the command line tool encode the slash as %2F.
        $job = $this->job($this->patchJson("{$base}/agency%2Fclient", ['active' => true])->assertAccepted()->json('job.id'));
        $this->assertSame([['args' => ['theme', 'activate', 'agency/client']]], $job->payload['steps']);
        $this->finish($job, JobState::Succeeded, ['output' => '', 'failed' => []]);
        $this->deleteJson("{$base}/agency%2Fclient")->assertAccepted();
        $this->patchJson("{$base}/agency%2Fclient%2Fx", ['active' => true])->assertNotFound();
    }

    public function test_a_failed_activation_keeps_the_output_and_the_state_of_the_site(): void
    {
        $website = $this->wordpress();
        $job = $this->job($this->patchJson("/api/v1/websites/{$website->id}/wordpress/plugins/hello", ['active' => true])->json('job.id'));
        // The agent sends the output and the state of the site after the undo.
        $plugins = self::PLUGINS;
        $plugins[1]['version'] = '1.7.3';
        $this->finish($job, JobState::Failed, ['output' => "$ wp plugin activate\n$ wp plugin deactivate", 'failed' => [], 'wordpress' => ['version' => '6.8.1', 'plugins' => $plugins, 'themes' => self::THEMES]],
            'WordPress does not load: PHP Fatal error; the agent undid the change');

        $command = WordPressCommand::where('agent_job_id', $job->id)->firstOrFail();
        $this->assertSame('failed', $command->status);
        $this->assertStringContainsString("$ wp plugin deactivate\n", (string) $command->output);
        $this->assertStringContainsString('the agent undid the change', (string) $command->output);
        $site = $website->wordpress()->first();
        $this->assertSame(WordPressSite::READY, $site->status);
        $this->assertSame('1.7.3', $site->plugins[1]['version']);
    }

    public function test_a_new_password_goes_on_stdin_and_the_panel_does_not_keep_it(): void
    {
        $website = $this->wordpress();
        $url = "/api/v1/websites/{$website->id}/wordpress/users/3/password";
        // The panel knows the users after a check.
        $this->postJson($url)->assertJsonValidationErrors('user');
        $website->wordpress->update(['users' => self::USERS]);

        $response = $this->postJson($url)->assertAccepted()->assertJsonPath('job.title', 'Set the password of the WordPress user max');
        $password = $response->json('password');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{24}$/', $password);
        $job = $this->job($response->json('job.id'));
        $this->assertSame([['args' => ['user', 'update', '3', '--skip-email', '--prompt=user_pass', ...self::SAFE], 'stdin' => $password."\n"]], $job->payload['steps']);
        $command = WordPressCommand::where('agent_job_id', $job->id)->firstOrFail();
        $this->assertStringNotContainsString($password, $command->command);

        $this->finish($job, JobState::Succeeded, ['output' => 'Success: Updated user 3.', 'failed' => []]);
        $this->assertSame([['args' => ['user', 'update', '3', '--skip-email', '--prompt=user_pass', ...self::SAFE]]], $job->fresh()->payload['steps']);
        $this->assertStringNotContainsString($password, (string) $job->fresh()->getRawOriginal('payload'));
        $this->postJson("/api/v1/websites/{$website->id}/wordpress/users/9/password")->assertJsonValidationErrors('user');
    }

    public function test_a_sign_in_link_works_one_time_for_five_minutes(): void
    {
        $website = $this->wordpress(['users' => self::USERS]);
        $url = "/api/v1/websites/{$website->id}/wordpress/sign-in";
        // A sign-in link does not wait for a different WordPress job.
        app(JobDispatcher::class)->dispatch($website->server, AgentAction::CheckWordPress, ['websiteId' => $website->id], 'Check', $website);

        $response = $this->postJson($url)->assertAccepted()->assertJsonPath('user.id', 1)->assertJsonPath('user.login', 'jane')->assertJsonPath('expiresInSeconds', 300);
        $this->assertMatchesRegularExpression('#^https://acme\.example/wp-login\.php\?cloudfactory-sign-in=[A-Za-z0-9_-]{43}$#', $response->json('url'));
        $token = substr($response->json('url'), strrpos($response->json('url'), '=') + 1);
        $job = $this->job($response->json('job.id'));
        // The agent writes the link, so the 5 minutes start when the job runs.
        $this->assertSame(['tokenHash' => hash('sha256', $token), 'userId' => 1, 'seconds' => 300], $job->payload['signIn']);
        $this->assertSame([], $job->payload['steps']);
        $this->assertTrue($job->payload['noCheck']);
        $this->assertStringNotContainsString($token, (string) $job->getRawOriginal('payload'));
        $this->assertFalse(WordPressCommand::where('agent_job_id', $job->id)->exists());
        $this->assertDatabaseHas('audit_entries', ['action' => 'Made WordPress sign-in link', 'target' => 'acme.example: jane']);

        $this->postJson($url, ['userId' => 3])->assertAccepted()->assertJsonPath('user.login', 'max');
        $this->postJson($url, ['userId' => 8])->assertJsonValidationErrors('user');
        // With no list of users, the link is for the administrator that the panel made.
        $website->wordpress->update(['users' => null]);
        $response = $this->postJson($url)->assertAccepted()->assertJsonPath('user.login', 'jane')->assertJsonPath('user.id', null);
        $this->assertSame(['userLogin' => 'jane'], array_intersect_key($this->job($response->json('job.id'))->payload['signIn'], ['userId' => 0, 'userLogin' => 0]));
        $website->wordpress->update(['admin_user' => null]);
        $this->postJson($url)->assertJsonValidationErrors('user');
    }

    public function test_a_sign_in_link_uses_https_and_a_domain_of_the_website(): void
    {
        $website = $this->wordpress(['users' => self::USERS]);
        $website->domains()->create(['name' => 'www.acme.example', 'kind' => 'alias', 'verification_token' => 'cf-x', 'verified_at' => now()]);
        $website->domains()->create(['name' => 'new.acme.example', 'kind' => 'alias', 'verification_token' => 'cf-y']);
        $url = "/api/v1/websites/{$website->id}/wordpress/sign-in";
        foreach ([
            'http://acme.example' => 'https://acme.example/wp-login.php',
            'https://www.acme.example/blog/' => 'https://www.acme.example/blog/wp-login.php',
            'https://evil.example' => 'https://acme.example/wp-login.php',
            'https://new.acme.example' => 'https://acme.example/wp-login.php',
            'https://acme.example:8443' => 'https://acme.example/wp-login.php',
            '' => 'https://acme.example/wp-login.php',
        ] as $siteUrl => $want) {
            $website->wordpress->update(['site_url' => $siteUrl ?: null]);
            $link = $this->postJson($url)->assertAccepted()->json('url');
            $this->assertStringStartsWith($want.'?cloudfactory-sign-in=', $link, $siteUrl);
        }
    }

    public function test_the_debug_mode_changes_wp_config(): void
    {
        $website = $this->wordpress();
        $url = "/api/v1/websites/{$website->id}/wordpress";

        $response = $this->patchJson($url, ['debug' => true])->assertAccepted()->assertJsonPath('job.title', 'Turn on the debug mode of WordPress');
        $job = $this->job($response->json('job.id'));
        // The visitors do not see the errors: WP_DEBUG_DISPLAY is false before WP_DEBUG is true.
        $this->assertSame([
            ['args' => ['config', 'set', 'WP_DEBUG_DISPLAY', 'false', '--raw', '--type=constant']],
            ['args' => ['config', 'set', 'WP_DEBUG_LOG', 'false', '--raw', '--type=constant']],
            ['args' => ['config', 'set', 'WP_DEBUG', 'true', '--raw', '--type=constant']],
        ], $job->payload['steps']);
        $this->finish($job, JobState::Succeeded, ['output' => '', 'failed' => [], 'wordpress' => ['version' => '6.8.1', 'plugins' => self::PLUGINS, 'themes' => self::THEMES, 'debug' => true]]);
        $this->getJson($url)->assertJsonPath('wordpress.debug', true);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed WordPress debug mode', 'target' => 'acme.example: on']);

        $job = $this->job($this->patchJson($url, ['debug' => false])->assertAccepted()->json('job.id'));
        $this->assertSame([['args' => ['config', 'set', 'WP_DEBUG', 'false', '--raw', '--type=constant']]], $job->payload['steps']);
        // One change of the debug mode at a time. The automatic updates have no job.
        $this->patchJson($url, ['debug' => true])->assertStatus(409);
        $this->finish($job, JobState::Succeeded, ['output' => '', 'failed' => []]);
        $this->patchJson($url, ['autoUpdates' => ['plugins' => true]])->assertOk()->assertJsonPath('job', null)->assertJsonPath('wordpress.autoUpdates.plugins', true);
        $this->patchJson($url, [])->assertJsonValidationErrors('autoUpdates');
        $website->forceFill(['status' => 'stopped'])->save();
        $this->patchJson($url, ['debug' => true])->assertStatus(409);
    }

    public function test_a_change_of_the_plugins_empties_the_page_cache(): void
    {
        $website = $this->wordpress();
        $website->update(['edge' => ['cache' => ['enabled' => true, 'ttlSeconds' => 600, 'exclude' => []]]]);

        $job = $this->job($this->patchJson("/api/v1/websites/{$website->id}/wordpress/plugins/akismet", ['active' => false])->json('job.id'));
        $this->finish($job, JobState::Succeeded, ['output' => '', 'failed' => []]);
        $this->assertSame(1, AgentJob::where('action', AgentAction::PurgeWebsiteCache)->count());
        // A new password does not change the pages.
        $website->wordpress->update(['users' => self::USERS]);
        $this->finish($this->job($this->postJson("/api/v1/websites/{$website->id}/wordpress/users/1/password")->json('job.id')), JobState::Succeeded, ['output' => '', 'failed' => []]);
        $this->assertSame(1, AgentJob::where('action', AgentAction::PurgeWebsiteCache)->count());
    }

    public function test_the_allow_list_of_wp_admin(): void
    {
        $website = $this->wordpress();
        $url = "/api/v1/websites/{$website->id}/security";

        $this->patchJson($url, ['wordpressAdmin' => ['allow' => ['203.0.113.7/24', '2001:DB8::1']]])->assertAccepted()
            ->assertJsonPath('security.wordpressAdmin.allow', ['203.0.113.0/24', '2001:db8::1'])->assertJsonPath('job.action', 'SetWebsiteSecurity');
        $this->assertSame(['203.0.113.0/24', '2001:db8::1'], WebsiteSecurity::forAgent($website->fresh())['adminAllow']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed website protection', 'target' => 'acme.example: WordPress administration (2 allowed)']);
        $this->getJson($url)->assertJsonPath('security.wordpressAdmin.allow.1', '2001:db8::1');

        $this->patchJson($url, ['wordpressAdmin' => ['allow' => ['not an address']]])->assertJsonValidationErrors('wordpressAdmin.allow.0');
        $this->patchJson($url, ['wordpressAdmin' => []])->assertJsonValidationErrors('wordpressAdmin');
        $this->patchJson($url, ['wordpressAdmin' => ['allow' => []]])->assertAccepted();
        $this->assertNull(WebsiteSecurity::forAgent($website->fresh()));
    }

    public function test_only_users_of_the_customer_use_the_tools(): void
    {
        $website = $this->wordpress(['users' => self::USERS]);
        $this->actingWith($this->user(Role::Owner, $this->customer(null, ['name' => 'Other Ltd', 'email' => 'it@other.example'])));
        $base = "/api/v1/websites/{$website->id}/wordpress";
        $this->postJson("{$base}/sign-in")->assertNotFound();
        $this->postJson("{$base}/plugins", ['source' => 'wordfence'])->assertNotFound();
        $this->getJson("{$base}/users")->assertNotFound();
        $this->postJson("{$base}/users/1/password")->assertNotFound();
        $this->assertFalse(AgentJob::where('action', AgentAction::ConfigureWordPress)->exists());
    }
}
