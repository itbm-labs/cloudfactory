<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\DatabaseUser;
use App\Models\Website;
use App\Models\WordPressSite;
use App\Services\JobOutcome;
use App\Services\WordPress;
use App\Services\WordPressObjectCache;
use Tests\TestCase;

/** The object cache of a WordPress site: Redis Object Cache with a Valkey database of the website. */
class WordPressObjectCacheTest extends TestCase
{
    private const INVENTORY = [
        'version' => '6.8.1', 'siteUrl' => 'https://acme.example',
        'plugins' => [['name' => 'redis-cache', 'title' => 'Redis Object Cache', 'status' => 'active', 'version' => '3.0.2', 'update' => null]],
        'themes' => [['name' => 'twentytwentyfive', 'title' => 'Twenty Twenty-Five', 'status' => 'active', 'version' => '1.2']],
    ];

    /** A website with a WordPress site that is ready and its MariaDB database, on a server with Valkey. */
    private function wordpress(array $server = [], string $unixUser = 'acme_x7k2'): Website
    {
        $server = $this->server($server + ['agent_features' => [WordPress::FEATURE], 'database_engines' => ['mariadb', 'postgresql', 'valkey'], 'database_instances' => true]);
        $website = $this->website($this->customer(), $server, $this->image(), $unixUser === 'acme_x7k2' ? 'acme.example' : 'other.example', ['unix_user' => $unixUser]);
        $database = $website->databases()->create(['engine' => 'mariadb', 'name' => $unixUser.'_wp', 'database_server_id' => $this->databaseServerOf($website)->id]);
        $website->wordpress()->create(['status' => WordPressSite::READY, 'database_id' => $database->id, 'version' => '6.8.1', 'site_url' => 'https://acme.example']);
        $this->actingWith($this->user(Role::Owner, $website->customer));

        return $website;
    }

    private function finish(AgentJob $job, JobState $state, array $result = [], ?string $error = null): void
    {
        app(JobOutcome::class)->started($job);
        app(JobOutcome::class)->finish($job, $state, $error, $result);
    }

    /** Turns the object cache on, and finishes the job. */
    private function turnOn(Website $website): AgentJob
    {
        $job = AgentJob::findOrFail($this->patchJson("/api/v1/websites/{$website->id}/wordpress", ['objectCache' => true])->assertAccepted()->json('job.id'));
        $this->finish($job, JobState::Succeeded, ['number' => 3, 'wordpress' => self::INVENTORY]);

        return $job;
    }

    public function test_the_object_cache_turns_on_with_a_valkey_database_of_the_website(): void
    {
        $website = $this->wordpress();
        $url = "/api/v1/websites/{$website->id}/wordpress";

        $response = $this->patchJson($url, ['objectCache' => true])->assertAccepted()
            ->assertJsonPath('job.action', 'SetWordPressObjectCache')->assertJsonPath('job.title', 'Turn on the object cache of WordPress on acme.example')
            ->assertJsonPath('wordpress.objectCache', ['on' => false, 'databaseId' => Database::where('name', 'acme_x7k2_wpcache')->value('id'), 'database' => 'acme_x7k2_wpcache']);
        $job = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame(AgentAction::SetWordPressObjectCache->steps(), $job->steps);
        $p = $job->payload;
        $this->assertSame([$website->id, 'acme_x7k2', true, 'acme_x7k2_wpcache', 'valkey', 6379], [$p['websiteId'], $p['unixUser'], $p['on'], $p['database'], $p['databaseServer']['engine'], $p['databaseServer']['port']]);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{24}$/', $p['password']);
        // The panel makes a Valkey database server of the customer on the server of the website.
        $server = DatabaseServer::findOrFail($p['databaseServer']['id']);
        $this->assertSame([$website->server_id, DatabaseServer::STARTING], [$server->server_id, $server->status]);
        $user = DatabaseUser::where(['engine' => 'valkey', 'name' => 'acme_x7k2_wpcache'])->firstOrFail();
        $this->assertSame(['readwrite'], $user->databases()->pluck('privileges')->all());
        // One WordPress job at a time.
        $this->patchJson($url, ['objectCache' => false])->assertStatus(409);
        $this->patchJson($url, ['debug' => true])->assertStatus(409);

        $this->finish($job, JobState::Succeeded, ['number' => 3, 'wordpress' => self::INVENTORY]);
        $this->getJson($url)->assertJsonPath('wordpress.objectCache.on', true)->assertJsonPath('wordpress.objectCache.database', 'acme_x7k2_wpcache')
            ->assertJsonPath('wordpress.plugins.0.name', 'redis-cache');
        $this->assertSame(3, Database::where('name', 'acme_x7k2_wpcache')->value('number'));
        $this->assertSame(DatabaseServer::RUNNING, $server->fresh()->status);
        $this->assertArrayNotHasKey('password', $job->fresh()->payload);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed WordPress object cache', 'target' => 'acme.example: on']);
        $this->patchJson($url, ['objectCache' => true])->assertJsonValidationErrors(['objectCache' => 'The object cache is on.']);
    }

    public function test_the_object_cache_turns_off_and_removes_its_database(): void
    {
        $website = $this->wordpress();
        $url = "/api/v1/websites/{$website->id}/wordpress";
        $on = $this->turnOn($website);

        $job = AgentJob::findOrFail($this->patchJson($url, ['objectCache' => false])->assertAccepted()->assertJsonPath('job.steps', WordPressObjectCache::OFF_STEPS)->json('job.id'));
        $this->assertSame(['websiteId' => $website->id, 'unixUser' => 'acme_x7k2', 'on' => false, 'database' => 'acme_x7k2_wpcache', 'databaseServer' => $on->payload['databaseServer']], $job->payload);
        $this->finish($job, JobState::Succeeded, ['wordpress' => self::INVENTORY]);
        $this->getJson($url)->assertJsonPath('wordpress.objectCache', ['on' => false, 'databaseId' => null, 'database' => null]);
        $this->assertFalse(Database::where('name', 'acme_x7k2_wpcache')->exists() || DatabaseUser::where('name', 'acme_x7k2_wpcache')->exists());
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed WordPress object cache', 'target' => 'acme.example: off']);
        $this->patchJson($url, ['objectCache' => false])->assertJsonValidationErrors(['objectCache' => 'The object cache is off.']);

        // The next time, the Valkey database gets the same name again.
        $this->turnOn($website);
        $this->assertTrue($website->wordpress->fresh()->object_cache);
        $this->assertSame('acme_x7k2_wpcache', $website->wordpress->fresh()->objectCacheDatabase->name);
    }

    public function test_after_a_move_of_the_website_the_old_server_removes_the_valkey_database(): void
    {
        $website = $this->wordpress();
        $url = "/api/v1/websites/{$website->id}/wordpress";
        $on = $this->turnOn($website);
        $old = $website->server;
        // The website moved. Its Valkey database stays on the old server.
        $website->update(['server_id' => $this->server(['name' => 'web-9', 'agent_features' => [WordPress::FEATURE], 'database_engines' => ['mariadb', 'valkey']])->id]);

        $job = AgentJob::findOrFail($this->patchJson($url, ['objectCache' => false])->assertAccepted()->json('job.id'));
        $this->assertSame(['websiteId' => $website->id, 'unixUser' => 'acme_x7k2', 'on' => false], $job->payload);
        $this->assertSame($website->server_id, $job->server_id);
        $this->finish($job, JobState::Succeeded, ['wordpress' => self::INVENTORY]);
        $this->getJson($url)->assertJsonPath('wordpress.objectCache', ['on' => false, 'databaseId' => null, 'database' => null]);

        $delete = AgentJob::where('action', AgentAction::DeleteDatabase)->firstOrFail();
        $this->assertSame($old->id, $delete->server_id);
        $this->assertSame(['valkey', 'acme_x7k2_wpcache', ['acme_x7k2_wpcache'], $on->payload['databaseServer']['id'], $website->customer_id],
            [$delete->payload['engine'], $delete->payload['name'], $delete->payload['users'], $delete->payload['databaseServer'], $delete->payload['customer']]);
        $this->finish($delete, JobState::Succeeded);
        $this->assertFalse(Database::where('name', 'acme_x7k2_wpcache')->exists() || DatabaseUser::where('name', 'acme_x7k2_wpcache')->exists());
    }

    public function test_a_failed_change_leaves_a_clear_state(): void
    {
        $website = $this->wordpress();
        $url = "/api/v1/websites/{$website->id}/wordpress";

        // The agent undid all steps and removed the Valkey database. The panel removes its rows.
        $job = AgentJob::findOrFail($this->patchJson($url, ['objectCache' => true])->assertAccepted()->json('job.id'));
        $this->finish($job, JobState::Failed, ['number' => 0, 'wordpress' => self::INVENTORY], 'Turn on the object cache: wp redis enable: Error: A foreign object cache drop-in was found.');
        $this->getJson($url)->assertJsonPath('wordpress.objectCache', ['on' => false, 'databaseId' => null, 'database' => null]);
        $this->assertFalse(Database::where('name', 'acme_x7k2_wpcache')->exists() || DatabaseUser::where('name', 'acme_x7k2_wpcache')->exists());

        // A failed job to turn it off: the object cache stays on, and the owner can try again.
        $this->turnOn($website);
        $off = AgentJob::findOrFail($this->patchJson($url, ['objectCache' => false])->assertAccepted()->json('job.id'));
        $this->finish($off, JobState::Failed, [], 'Turn off the object cache: wp eval: Error: PHP could not remove');
        $this->getJson($url)->assertJsonPath('wordpress.objectCache.on', true)->assertJsonPath('wordpress.objectCache.database', 'acme_x7k2_wpcache');

        // The agent removed the object cache, and then WordPress did not load: the object cache is off.
        $off = AgentJob::findOrFail($this->patchJson($url, ['objectCache' => false])->assertAccepted()->json('job.id'));
        $this->finish($off, JobState::Failed, ['removed' => true, 'wordpress' => self::INVENTORY], 'Check WordPress: WordPress does not load: PHP Fatal error');
        $this->getJson($url)->assertJsonPath('wordpress.objectCache', ['on' => false, 'databaseId' => null, 'database' => null]);
        $this->assertFalse(Database::where('name', 'acme_x7k2_wpcache')->exists() || DatabaseUser::where('name', 'acme_x7k2_wpcache')->exists());
    }

    public function test_the_object_cache_needs_valkey_a_ready_site_and_the_scope_of_databases(): void
    {
        $website = $this->wordpress(['database_engines' => ['mariadb', 'postgresql']], 'other_ab12');
        $url = "/api/v1/websites/{$website->id}/wordpress";
        $this->patchJson($url, ['objectCache' => true])->assertJsonValidationErrors('objectCache');
        $this->assertFalse(Database::where('engine', 'valkey')->exists());

        $website = $this->wordpress();
        $url = "/api/v1/websites/{$website->id}/wordpress";
        $this->patchJson($url, ['objectCache' => true, 'debug' => true])->assertJsonValidationErrors('debug');
        // One change in each request: the automatic updates do not change when the object cache cannot.
        $this->patchJson($url, ['objectCache' => true, 'autoUpdates' => ['plugins' => true]])->assertJsonValidationErrors('objectCache');
        $this->assertFalse((bool) $website->wordpress->fresh()->auto_update_plugins);
        $this->patchJson($url, ['objectCache' => 'yes'])->assertJsonValidationErrors('objectCache');
        $website->wordpress->update(['status' => WordPressSite::CHECKING]);
        $this->patchJson($url, ['objectCache' => true])->assertStatus(409);
        $website->wordpress->update(['status' => WordPressSite::READY]);

        $token = $this->user(Role::Owner, $website->customer)->createToken('ci', ['websites:write'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->patchJson($url, ['objectCache' => true])->assertForbidden();
        $this->assertFalse(Database::where('engine', 'valkey')->exists());
    }

    public function test_the_valkey_database_of_the_object_cache_stays_until_the_object_cache_is_off(): void
    {
        $website = $this->wordpress();
        $this->turnOn($website);
        $database = Database::where('name', 'acme_x7k2_wpcache')->firstOrFail();
        $user = DatabaseUser::where('name', 'acme_x7k2_wpcache')->firstOrFail();

        $this->deleteJson("/api/v1/websites/{$website->id}/databases/{$database->id}")->assertStatus(409)->assertJsonPath('message', fn (string $m) => str_contains($m, 'Turn off the object cache'));
        $this->patchJson("/api/v1/websites/{$website->id}/database-users/{$user->id}", ['resetPassword' => true])->assertStatus(409);
        // The plugin of the object cache stays active and installed.
        $this->patchJson("/api/v1/websites/{$website->id}/wordpress/plugins/redis-cache", ['active' => false])->assertJsonValidationErrors(['name' => 'Turn off the object cache']);
        $this->deleteJson("/api/v1/websites/{$website->id}/wordpress/plugins/redis-cache")->assertJsonValidationErrors(['name' => 'Turn off the object cache']);
        $this->assertFalse(AgentJob::whereIn('action', [AgentAction::DeleteDatabase, AgentAction::SetDatabaseUser, AgentAction::ConfigureWordPress])->exists());
    }

    public function test_a_staging_copy_gets_its_own_object_cache(): void
    {
        $website = $this->wordpress();
        $this->turnOn($website);

        $response = $this->postJson("/api/v1/websites/{$website->id}/staging")->assertAccepted();
        $copy = Website::findOrFail($response->json('website.id'));
        $to = $copy->unix_user.'_';
        $create = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame(['database' => $to.'wp', 'user' => $to.'app', 'objectCache' => $to.'wpcache'], $create->payload['copyWordpress']);
        $this->assertContains($to.'wpcache', array_column($create->payload['copyUsers'], 'name'));
        $site = $copy->wordpress;
        $this->assertTrue($site->object_cache);
        $this->assertSame($copy->databases()->where(['engine' => 'valkey', 'name' => $to.'wpcache'])->value('id'), $site->object_cache_database_id);
        $this->getJson("/api/v1/websites/{$copy->id}/wordpress")->assertJsonPath('wordpress.objectCache.database', $to.'wpcache');
        // The live site keeps its own Valkey database.
        $this->assertSame('acme_x7k2_wpcache', $website->wordpress->fresh()->objectCacheDatabase->name);
    }
}
