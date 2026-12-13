<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\Role;
use App\Enums\TeamRole;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\Project;
use App\Models\ProjectEnvironment;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\Projects\Variables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Projects (docs/projects.md): the environments of a project, the shared variables, the order
 * in which a website gets them, and the jobs that give new variables to the websites.
 */
class ProjectTest extends TestCase
{
    private const AGENT = 'https://web-1.internal:7443/cloudfactory.agent.v1.AgentService/';

    private Customer $acme;

    private Website $shop;

    private Website $api;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        $this->acme = $this->customer();
        $server = $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]);
        $image = $this->image();
        $this->shop = $this->website($this->acme, $server, $image, 'shop.acme.example', ['environment' => ['APP_KEY' => 'shop-key', 'LOG_LEVEL' => 'info']]);
        $this->api = $this->website($this->acme, $server, $image, 'api.acme.example');
    }

    /** Makes a project with the environments "production" and "staging", as the owner. */
    private function project(array $body = []): array
    {
        return $this->postJson('/api/v1/projects', $body + ['name' => 'Shop', 'environments' => ['production', 'staging']])->assertCreated()->json();
    }

    private function environmentId(array $project, string $name): string
    {
        return collect($project['environments'])->firstWhere('name', $name)['id'];
    }

    /** The jobs SetRuntime of a website. */
    private function runtimeJobs(Website $website): int
    {
        return AgentJob::where(['website_id' => $website->id, 'action' => AgentAction::SetRuntime])->count();
    }

    public function test_an_owner_makes_a_project_with_environments(): void
    {
        $owner = $this->actingWith($this->user(Role::Owner, $this->acme));

        $this->postJson('/api/v1/projects', ['name' => 'Blog'])->assertCreated()
            ->assertJsonPath('name', 'Blog')->assertJsonPath('customerId', $this->acme->id)->assertJsonPath('description', '')
            ->assertJsonPath('environment', [])->assertJsonPath('environments.0.name', 'production')->assertJsonCount(1, 'environments')
            ->assertJsonPath('stack', null);
        $project = $this->project(['description' => 'The shop and its API.']);
        $this->assertSame(['production', 'staging'], array_column($project['environments'], 'name'));
        $this->assertTrue(AuditEntry::where(['action' => 'Created project', 'target' => 'Shop', 'user_id' => $owner->id])->exists());

        // The names are unique, and an environment has a short name.
        $this->postJson('/api/v1/projects', ['name' => 'Shop'])->assertJsonValidationErrors(['name' => 'This customer has a project with this name.']);
        $this->postJson('/api/v1/projects', ['name' => "Two\nlines"])->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/projects', ['name' => 'Other', 'environments' => ['Production']])->assertJsonValidationErrors('environments.0');
        $this->postJson('/api/v1/projects', ['name' => 'Other', 'environments' => ['live', 'live']])->assertJsonValidationErrors('environments.1');
        $this->postJson("/api/v1/projects/{$project['id']}/environments", ['name' => 'staging'])->assertJsonValidationErrors('name');
        $this->postJson("/api/v1/projects/{$project['id']}/environments", ['name' => 'preview'])->assertCreated()->assertJsonPath('environments.2.name', 'preview');
        $this->patchJson('/api/v1/project-environments/'.$this->environmentId($project, 'staging'), ['name' => 'production'])->assertJsonValidationErrors('name');
        $this->patchJson('/api/v1/project-environments/'.$this->environmentId($project, 'staging'), ['name' => 'stage'])->assertOk()->assertJsonPath('environments.1.name', 'stage');
        $this->patchJson("/api/v1/projects/{$project['id']}", ['name' => 'Blog'])->assertJsonValidationErrors('name');
        $this->patchJson("/api/v1/projects/{$project['id']}", ['name' => 'Online shop', 'description' => null])->assertOk()->assertJsonPath('name', 'Online shop')->assertJsonPath('description', '');
        $this->assertSame(['Blog', 'Online shop'], array_column($this->getJson('/api/v1/projects')->assertOk()->json('data'), 'name'));

        // An owner cannot make a project for a different customer, and cannot see one.
        $other = $this->customer(attributes: ['name' => 'Other Ltd', 'email' => 'it@other.example']);
        $this->postJson('/api/v1/projects', ['name' => 'Theirs', 'customerId' => $other->id])->assertJsonValidationErrors('customerId');
        $theirs = Project::create(['customer_id' => $other->id, 'name' => 'Theirs']);
        $env = $theirs->environments()->create(['name' => 'production']);
        $this->getJson("/api/v1/projects/{$theirs->id}")->assertNotFound();
        $this->patchJson("/api/v1/project-environments/{$env->id}/environment", ['variables' => ['A' => 'b']])->assertNotFound();
        $this->assertSame(['Blog', 'Online shop'], array_column($this->getJson('/api/v1/projects')->json('data'), 'name'));
        // An administrator sees all projects.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        $this->assertSame(['Blog', 'Online shop', 'Theirs'], array_column($this->getJson('/api/v1/projects')->json('data'), 'name'));
    }

    public function test_a_website_gets_the_variables_of_its_project_then_of_its_environment_then_its_own(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $project = $this->project();
        $production = $this->environmentId($project, 'production');
        $this->patchJson("/api/v1/projects/{$project['id']}/environment", ['variables' => ['MAIL_FROM' => 'shop@acme.example', 'LOG_LEVEL' => 'warning', 'SENTRY_DSN' => 'https://s3cret@sentry.example/1']])
            ->assertOk()->assertJsonPath('project.environment', ['LOG_LEVEL', 'MAIL_FROM', 'SENTRY_DSN'])->assertJsonPath('jobs', []);
        $this->patchJson("/api/v1/project-environments/{$production}/environment", ['variables' => ['APP_ENV' => 'production', 'MAIL_FROM' => 'orders@acme.example']])
            ->assertOk()->assertJsonPath('project.environments.0.environment', ['APP_ENV', 'MAIL_FROM']);

        // The website joins the environment, and gets a new container with the variables.
        $answer = $this->putJson("/api/v1/websites/{$this->shop->id}/project", ['environmentId' => $production])->assertAccepted()
            ->assertJsonPath('website.project', ['id' => $project['id'], 'name' => 'Shop', 'environmentId' => $production, 'environmentName' => 'production', 'variables' => ['APP_ENV', 'LOG_LEVEL', 'MAIL_FROM', 'SENTRY_DSN']])
            ->assertJsonPath('website.environment', ['APP_KEY', 'LOG_LEVEL'])->assertJsonPath('job.action', 'SetRuntime')->json();
        // The website keeps its own value of LOG_LEVEL. The environment replaces MAIL_FROM.
        $this->assertSame(['APP_ENV' => 'production', 'APP_KEY' => 'shop-key', 'LOG_LEVEL' => 'info', 'MAIL_FROM' => 'orders@acme.example', 'SENTRY_DSN' => 'https://s3cret@sentry.example/1'],
            Variables::forWebsite($this->shop->fresh()));
        // The values are not in the database in clear, not in the job and not in the API.
        $this->assertStringNotContainsString('s3cret', (string) DB::table('projects')->value('environment'));
        $job = AgentJob::findOrFail($answer['job']['id']);
        $this->assertStringNotContainsString('s3cret', json_encode($job->payload));
        $this->assertStringNotContainsString('s3cret', json_encode($this->getJson("/api/v1/projects/{$project['id']}")->json()));
        $this->assertStringNotContainsString('s3cret', json_encode($this->getJson("/api/v1/websites/{$this->shop->id}")->json()));
        $this->assertSame([$this->shop->id], array_column($this->getJson("/api/v1/projects/{$project['id']}")->json('environments.0.websites'), 'id'));

        // The panel adds the merged values when it sends the job.
        Http::fake([self::AGENT.'*' => Http::response(['jobId' => $job->id])]);
        (new SendJobToAgent($job->id))->handle(app(AgentClient::class));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/SetRuntime') && (array) $r['website']['environment'] === Variables::forWebsite($this->shop->fresh()));

        // The same environment again changes nothing.
        $this->putJson("/api/v1/websites/{$this->shop->id}/project", ['environmentId' => $production])->assertOk()->assertJsonPath('job', null);
    }

    public function test_a_change_of_the_shared_variables_starts_a_new_container_only_for_the_websites_that_it_changes(): void
    {
        $owner = $this->actingWith($this->user(Role::Owner, $this->acme));
        $project = $this->project();
        $production = $this->environmentId($project, 'production');
        $staging = $this->environmentId($project, 'staging');
        $failed = $this->website($this->acme, $this->shop->server, $this->shop->image, 'failed.acme.example', ['status' => 'failed']);
        foreach ([$this->shop, $failed] as $website) {
            $website->update(['project_environment_id' => $production]);
        }
        $this->api->update(['project_environment_id' => $staging]);

        // A variable of the project: each website that it changes gets a job. A website that the
        // panel could not make has no container.
        $answer = $this->patchJson("/api/v1/projects/{$project['id']}/environment", ['variables' => ['MAIL_FROM' => 'shop@acme.example']])->assertAccepted()->json();
        $this->assertCount(2, $answer['jobs']);
        $this->assertSame(['Apply project variables'], array_values(array_unique(array_column($answer['jobs'], 'title'))));
        $this->assertSame([1, 1, 0], [$this->runtimeJobs($this->shop), $this->runtimeJobs($this->api), $this->runtimeJobs($failed)]);
        $this->assertTrue(AuditEntry::where(['action' => 'Changed project variables', 'target' => 'Shop: MAIL_FROM', 'user_id' => $owner->id])->exists());

        // The website has its own value of LOG_LEVEL, so a shared LOG_LEVEL does not change it.
        $answer = $this->patchJson("/api/v1/projects/{$project['id']}/environment", ['variables' => ['LOG_LEVEL' => 'warning']])->assertAccepted()->json();
        $this->assertSame([$this->api->id], array_column($answer['jobs'], 'websiteId'));
        // A variable of the environment "staging" changes only the website in it.
        $answer = $this->patchJson("/api/v1/project-environments/{$staging}/environment", ['variables' => ['APP_ENV' => 'staging']])->assertAccepted()->json();
        $this->assertSame([$this->api->id], array_column($answer['jobs'], 'websiteId'));
        $this->assertSame(['APP_ENV' => 'staging', 'LOG_LEVEL' => 'warning', 'MAIL_FROM' => 'shop@acme.example'], Variables::forWebsite($this->api->fresh()));
        // The same values make no job.
        $this->patchJson("/api/v1/project-environments/{$staging}/environment", ['variables' => ['APP_ENV' => 'staging']])->assertOk()->assertJsonPath('jobs', []);
        // null removes a variable.
        $this->patchJson("/api/v1/project-environments/{$staging}/environment", ['variables' => ['APP_ENV' => null]])->assertAccepted()->assertJsonPath('project.environments.1.environment', []);

        // The names and the values have the rules of the variables of a website.
        foreach (['PORT', 'CF_X', '1A', 'A-B'] as $name) {
            $this->patchJson("/api/v1/projects/{$project['id']}/environment", ['variables' => [$name => 'x']])->assertJsonValidationErrors("variables.{$name}");
        }
        $this->patchJson("/api/v1/projects/{$project['id']}/environment", ['variables' => ['A' => "x\ny"]])->assertJsonValidationErrors('variables.A');
    }

    public function test_the_total_of_the_variables_of_a_website_stays_in_the_limit_of_the_agent(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $project = $this->project();
        $production = $this->environmentId($project, 'production');
        $this->shop->update(['project_environment_id' => $production]);
        // The website has 2 variables. 48 shared variables make 50, the limit.
        $many = [];
        for ($i = 0; $i < 48; $i++) {
            $many["SHARED_{$i}"] = 'x';
        }
        $this->patchJson("/api/v1/projects/{$project['id']}/environment", ['variables' => $many])->assertAccepted();
        $this->patchJson("/api/v1/project-environments/{$production}/environment", ['variables' => ['ONE_MORE' => 'x']])
            ->assertJsonValidationErrors(['variables' => 'The website shop.acme.example would have 51 environment variables']);
        $this->patchJson("/api/v1/websites/{$this->shop->id}/environment", ['variables' => ['ONE_MORE' => 'x']])
            ->assertJsonValidationErrors(['variables' => 'would have 51 environment variables']);
        // A value of the website that replaces a shared value does not add a variable.
        $this->patchJson("/api/v1/websites/{$this->shop->id}/environment", ['variables' => ['SHARED_1' => 'y']])->assertAccepted();
        // A website with its own variables cannot join an environment with too many.
        $this->api->update(['environment' => ['A' => '1', 'B' => '2', 'C' => '3']]);
        $this->putJson("/api/v1/websites/{$this->api->id}/project", ['environmentId' => $production])->assertJsonValidationErrors('environmentId');
        $this->assertNull($this->api->fresh()->project_environment_id);
    }

    public function test_websites_and_database_servers_join_only_a_project_of_their_customer(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $project = $this->project();
        $production = $this->environmentId($project, 'production');
        $other = $this->customer(attributes: ['name' => 'Other Ltd', 'email' => 'it@other.example']);
        $theirs = Project::create(['customer_id' => $other->id, 'name' => 'Theirs']);
        $env = $theirs->environments()->create(['name' => 'production']);
        $this->putJson("/api/v1/websites/{$this->shop->id}/project", ['environmentId' => $env->id])->assertJsonValidationErrors('environmentId');
        $this->putJson("/api/v1/websites/{$this->shop->id}/project", ['environmentId' => 'nothing'])->assertJsonValidationErrors('environmentId');
        $this->putJson("/api/v1/websites/{$this->shop->id}/project", [])->assertJsonValidationErrors('environmentId');

        $database = $this->databaseServerOf($this->shop);
        $this->putJson("/api/v1/database-servers/{$database->id}/project", ['environmentId' => $production])->assertOk()
            ->assertJsonPath('project', ['id' => $project['id'], 'name' => 'Shop', 'environmentId' => $production, 'environmentName' => 'production']);
        $this->assertSame([$database->id], array_column($this->getJson("/api/v1/projects/{$project['id']}")->json('environments.0.databaseServers'), 'id'));
        // No stack made the database server.
        $this->getJson("/api/v1/projects/{$project['id']}")->assertJsonPath('environments.0.databaseServers.0.stackMember', null);
        $this->putJson("/api/v1/database-servers/{$database->id}/project", ['environmentId' => $env->id])->assertJsonValidationErrors('environmentId');
        $this->putJson("/api/v1/database-servers/{$database->id}/project", ['environmentId' => null])->assertOk()->assertJsonPath('project', null);

        // A website with no shared variables leaves the project with no job.
        $this->putJson("/api/v1/websites/{$this->api->id}/project", ['environmentId' => $production])->assertOk()->assertJsonPath('job', null);
        $this->putJson("/api/v1/websites/{$this->api->id}/project", ['environmentId' => null])->assertOk()->assertJsonPath('website.project', null);
        $this->assertTrue(AuditEntry::where(['action' => 'Removed website from project', 'target' => 'api.acme.example'])->exists());
    }

    public function test_a_removed_environment_or_project_keeps_its_websites(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $project = $this->project();
        $production = $this->environmentId($project, 'production');
        $staging = $this->environmentId($project, 'staging');
        $this->patchJson("/api/v1/project-environments/{$staging}/environment", ['variables' => ['APP_ENV' => 'staging']])->assertOk();
        $this->shop->update(['project_environment_id' => $production]);
        $this->api->update(['project_environment_id' => $staging]);
        $database = $this->databaseServerOf($this->api);
        $database->forceFill(['project_environment_id' => $staging])->save();

        // The website of the environment loses its variable, so it gets a new container.
        $answer = $this->deleteJson("/api/v1/project-environments/{$staging}")->assertAccepted()->json();
        $this->assertSame([$this->api->id], array_column($answer['jobs'], 'websiteId'));
        $this->assertSame([null, null], [$this->api->fresh()->project_environment_id, $database->fresh()->project_environment_id]);
        $this->assertSame([], Variables::forWebsite($this->api->fresh()));
        // A project keeps one environment.
        $this->deleteJson("/api/v1/project-environments/{$production}")->assertJsonValidationErrors('environment');

        // The project goes. The website stays, with its own variables. It had no shared variables,
        // so it gets no job.
        $this->deleteJson("/api/v1/projects/{$project['id']}")->assertOk()->assertJsonPath('jobs', []);
        $this->assertSame([0, 0], [Project::count(), ProjectEnvironment::count()]);
        $this->assertNull($this->shop->fresh()->project_environment_id);
        $this->assertSame(['APP_KEY' => 'shop-key', 'LOG_LEVEL' => 'info'], Variables::forWebsite($this->shop->fresh()));
    }

    public function test_a_staging_copy_goes_to_the_environment_staging(): void
    {
        $this->actingWith($this->user());
        $project = $this->postJson('/api/v1/projects', ['name' => 'Shop', 'customerId' => $this->acme->id, 'environments' => ['production', 'staging']])->assertCreated()->json();
        $production = $this->environmentId($project, 'production');
        $this->shop->update(['project_environment_id' => $production]);

        $this->postJson("/api/v1/websites/{$this->shop->id}/staging")->assertAccepted()
            ->assertJsonPath('website.project.environmentName', 'staging');
        // With no environment "staging", the copy stays in the environment of its source.
        $this->deleteJson('/api/v1/project-environments/'.$this->environmentId($project, 'staging'))->assertOk();
        $this->assertNull(Website::where('name', 'staging.shop.acme.example')->value('project_environment_id'));
        Website::where('name', 'staging.shop.acme.example')->first()->delete();
        $this->postJson("/api/v1/websites/{$this->shop->id}/staging")->assertAccepted()
            ->assertJsonPath('website.project.environmentId', $production);
    }

    public function test_a_staging_copy_that_does_not_fit_in_staging_stays_in_the_environment_of_its_source(): void
    {
        $project = Project::create(['customer_id' => $this->acme->id, 'name' => 'Shop', 'environment' => self::many('PROJECT', 10)]);
        $production = $project->environments()->create(['name' => 'production']);
        $staging = $project->environments()->create(['name' => ProjectEnvironment::STAGING, 'environment' => self::many('STAGING', 5)]);
        // 10 + 0 + 40 = 50 variables in the environment "production".
        $this->shop->update(['project_environment_id' => $production->id, 'environment' => self::many('OWN', 40)]);
        $this->actingWith($this->user());

        // The copy has the variables of its source, so it would have 55 variables in "staging".
        $this->postJson("/api/v1/websites/{$this->shop->id}/staging")->assertAccepted()->assertJsonPath('website.project.environmentId', $production->id);
        Website::where('name', 'staging.shop.acme.example')->first()->delete();
        // With 35 variables of its source, it has 50 variables in "staging".
        $this->shop->update(['environment' => self::many('OWN', 35)]);
        $this->postJson("/api/v1/websites/{$this->shop->id}/staging")->assertAccepted()->assertJsonPath('website.project.environmentId', $staging->id);
        $this->assertSame(50, count(Variables::forWebsite(Website::where('name', 'staging.shop.acme.example')->firstOrFail())));
    }

    public function test_an_unknown_customer_is_a_validation_error(): void
    {
        $this->actingWith($this->user());
        $this->postJson('/api/v1/projects', ['name' => 'Shop', 'customerId' => 'does-not-exist'])
            ->assertJsonValidationErrors(['customerId' => 'Select a customer that you control.']);
        $this->assertSame(0, Project::count());
    }

    public function test_a_variable_of_the_website_with_the_shared_value_starts_no_container(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->acme));
        $project = $this->project();
        $production = $this->environmentId($project, 'production');
        $this->patchJson("/api/v1/project-environments/{$production}/environment", ['variables' => ['LOG_LEVEL' => 'info']])->assertOk();
        $this->putJson("/api/v1/websites/{$this->shop->id}/project", ['environmentId' => $production])->assertOk()->assertJsonPath('job', null);

        // The website keeps the value of LOG_LEVEL from the environment. The panel keeps the
        // change, but the container gets the same variables.
        $this->patchJson("/api/v1/websites/{$this->shop->id}/environment", ['variables' => ['LOG_LEVEL' => null]])->assertOk()
            ->assertJsonPath('job', null)->assertJsonPath('website.environment', ['APP_KEY']);
        $this->assertSame(['APP_KEY' => 'shop-key'], $this->shop->fresh()->variables());
        $this->patchJson("/api/v1/websites/{$this->shop->id}/environment", ['variables' => ['LOG_LEVEL' => 'info']])->assertOk()->assertJsonPath('job', null);
        $this->assertSame(0, $this->runtimeJobs($this->shop));
        // A different value starts a new container.
        $this->patchJson("/api/v1/websites/{$this->shop->id}/environment", ['variables' => ['LOG_LEVEL' => 'debug']])->assertAccepted()->assertJsonPath('job.action', 'SetRuntime');
    }

    public function test_the_scopes_the_team_roles_and_the_suspension(): void
    {
        $owner = $this->user(Role::Owner, $this->acme);
        $this->actingWith($owner);
        $project = $this->project();
        $production = $this->environmentId($project, 'production');
        $this->shop->update(['project_environment_id' => $production]);
        $this->app['auth']->forgetGuards();

        // The projects use the scope of the websites.
        $this->actingWith($owner, ['databases:write']);
        $this->getJson('/api/v1/projects')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingWith($owner, ['websites:read']);
        $this->getJson('/api/v1/projects')->assertOk();
        $this->patchJson("/api/v1/projects/{$project['id']}/environment", ['variables' => ['A' => 'b']])->assertForbidden();
        $this->app['auth']->forgetGuards();

        // A member with a list of websites cannot see the projects, and cannot put a website of
        // the list in a project: the website would get the shared variables.
        $member = $this->user(Role::Owner, $this->acme);
        $member->forceFill(['team_role' => TeamRole::Collaborator, 'limited_websites' => true])->save();
        $member->websites()->sync([$this->api->id]);
        $this->actingWith($member);
        $this->getJson('/api/v1/projects')->assertForbidden();
        $this->putJson("/api/v1/websites/{$this->api->id}/project", ['environmentId' => $production])->assertForbidden();
        $this->app['auth']->forgetGuards();

        // A change that starts containers waits for the end of the suspension.
        $this->acme->forceFill(['suspended' => true])->save();
        $this->actingWith($owner);
        $this->patchJson("/api/v1/projects/{$project['id']}/environment", ['variables' => ['A' => 'b']])->assertStatus(409);
        $this->patchJson("/api/v1/projects/{$project['id']}", ['description' => 'Still fine'])->assertOk();
        // A change that gives new variables only to a website that the panel could not make
        // starts no container.
        $this->shop->update(['project_environment_id' => null]);
        $this->website($this->acme, $this->shop->server, $this->shop->image, 'failed.acme.example', ['status' => 'failed', 'project_environment_id' => $production]);
        $this->patchJson("/api/v1/projects/{$project['id']}/environment", ['variables' => ['A' => 'b']])->assertOk()->assertJsonPath('jobs', []);
        // A removal that changes the variables of no website is possible.
        $this->deleteJson('/api/v1/project-environments/'.$this->environmentId($project, 'staging'))->assertOk()->assertJsonPath('jobs', []);
        $this->shop->update(['project_environment_id' => $production]);
        $this->deleteJson("/api/v1/projects/{$project['id']}")->assertStatus(409);
        $this->assertSame(1, Project::count());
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
}
