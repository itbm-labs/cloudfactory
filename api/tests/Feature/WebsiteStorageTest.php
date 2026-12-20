<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\TeamRole;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\GitSource;
use App\Models\Preview;
use App\Models\Project;
use App\Models\ProjectEnvironment;
use App\Models\SecretAccount;
use App\Models\SecretRef;
use App\Models\Server;
use App\Models\StorageBucket;
use App\Models\StorageInstance;
use App\Models\StorageKey;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use App\Services\Storage\StorageWebsites;
use App\Services\WebsiteRemoval;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The storage of a website (docs/storage.md#website-storage): a bucket and a key that the
 * website gets in its environment variables while the key is active.
 */
class WebsiteStorageTest extends TestCase
{
    private const GB = 1024 ** 3;

    private const AGENT = 'https://web-1.internal:7443/cloudfactory.agent.v1.AgentService/';

    private Server $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = $this->server(['name' => 's3-1', 'roles' => ['storage'], 'storage_hostname' => 's3.host.example', 'storage_status' => 'running', 'agent_features' => ['storage']]);
    }

    private function site(?Customer $customer = null, string $name = 'shop.acme.example', string $family = 'frankenphp'): Website
    {
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        $customer ??= $this->customer($this->plan(['features' => ['storage_buckets' => 3, 'storage_bytes' => 10 * self::GB]]));
        $server = Server::where('name', 'web-1')->first() ?? $this->server(['name' => 'web-1', 'certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]);
        $image = $this->image($family === 'frankenphp' ? [] : ['name' => 'Static', 'family' => $family, 'php_version' => null, 'reference' => "ghcr.io/cloudfactory/{$family}"]);

        return $this->website($customer, $server, $image, $name);
    }

    private function finish(string $jobId, JobState $state = JobState::Succeeded): void
    {
        app(JobOutcome::class)->finish(AgentJob::findOrFail($jobId), $state, $state === JobState::Failed ? 'failed' : null, []);
    }

    /** The jobs of an answer, as "action: title". */
    private static function jobs(array $jobs): array
    {
        return array_map(fn (array $j) => "{$j['action']}: {$j['title']}", $jobs);
    }

    public function test_storage_makes_a_bucket_and_a_key_that_the_website_gets_in_its_variables(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = "/api/v1/websites/{$website->id}/storage";
        $this->getJson($url)->assertOk()->assertExactJson(['storage' => ['bucket' => null, 'key' => null, 'endpoint' => null, 'region' => 'us-east-1', 'variables' => []]]);

        // The first bucket of the customer also makes its storage instance and writes its keys.
        $response = $this->postJson($url)->assertAccepted()
            ->assertJsonPath('storage.bucket.websiteId', $website->id)
            ->assertJsonPath('storage.bucket.status', 'creating')
            ->assertJsonPath('storage.key.name', 'Website shop.acme.example')
            ->assertJsonPath('storage.key.websiteId', $website->id)
            ->assertJsonPath('storage.key.status', 'pending')
            ->assertJsonPath('storage.endpoint', 'https://s3.host.example')
            ->assertJsonPath('storage.variables', StorageWebsites::VARIABLES);
        $bucket = StorageBucket::findOrFail($response->json('storage.bucket.id'));
        $this->assertMatchesRegularExpression('/^shop-acme-example-[a-z0-9]{4}$/', $bucket->name);
        $this->assertSame([
            'SetStorageInstance: Create storage instance of Acme Ltd',
            "SetStorageBucket: Create bucket {$bucket->name}",
            'SetStorageKeys: Write the keys of the storage instance of Acme Ltd',
            'SetStorageKeys: Create key Website shop.acme.example',
        ], self::jobs($response->json('jobs')));
        $key = StorageKey::where('website_id', $website->id)->sole();
        $this->assertSame([$bucket->id => 'write'], $key->buckets->mapWithKeys(fn ($b) => [$b->id => $b->pivot->access])->all());
        // The storage jobs are jobs of the storage instance, not of the website.
        $this->assertNull(AgentJob::findOrFail($response->json('jobs.3.id'))->website_id);
        $this->postJson($url)->assertJsonValidationErrors(['website' => 'is on']);

        // A pending key gives no variables: SeaweedFS does not know it yet.
        $this->assertSame([], StorageWebsites::variablesFor($website));
        // When the agent wrote the key, the website starts again with the variables.
        $this->finish($response->json('jobs.3.id'));
        $runtime = AgentJob::where(['action' => AgentAction::SetRuntime->value, 'website_id' => $website->id])->sole();
        $this->assertSame('Apply storage variables', $runtime->title);
        $variables = StorageWebsites::variablesFor($website);
        $this->assertSame(StorageWebsites::VARIABLES, array_keys($variables));
        $this->assertSame(['AWS_BUCKET' => $bucket->name, 'AWS_DEFAULT_REGION' => 'us-east-1', 'AWS_ENDPOINT' => 'https://s3.host.example', 'AWS_ENDPOINT_URL_S3' => 'https://s3.host.example',
            'AWS_REGION' => 'us-east-1', 'AWS_USE_PATH_STYLE_ENDPOINT' => 'true', 'S3_BUCKET' => $bucket->name], array_diff_key($variables, ['AWS_ACCESS_KEY_ID' => 1, 'AWS_SECRET_ACCESS_KEY' => 1]));
        $this->assertSame([$key->access_key, $key->secret_key], [$variables['AWS_ACCESS_KEY_ID'], $variables['AWS_SECRET_ACCESS_KEY']]);

        // The values are not in the job, in the website or in the API. The panel adds them when
        // it sends the job, after the variables of the user.
        $website->update(['environment' => ['APP_ENV' => 'production']]);
        $this->assertStringNotContainsString($key->secret_key, json_encode($runtime->payload));
        $this->assertStringNotContainsString($key->secret_key, (string) DB::table('websites')->where('id', $website->id)->value('environment'));
        $this->assertStringNotContainsString($key->secret_key, $this->getJson($url)->getContent());
        $this->getJson("/api/v1/websites/{$website->id}")->assertJsonPath('data.environment', ['APP_ENV']);
        Http::fake([self::AGENT.'*' => Http::response(['jobId' => $runtime->id])]);
        (new SendJobToAgent($runtime->id))->handle(app(AgentClient::class));
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/SetRuntime') && (array) $r['website']['environment'] === ['APP_ENV' => 'production', ...$variables]);

        // While the storage is on, the names of the storage variables are not available, and the
        // storage variables count in the limit.
        $this->patchJson("/api/v1/websites/{$website->id}/environment", ['variables' => ['AWS_BUCKET' => 'other']])->assertJsonValidationErrors('variables.AWS_BUCKET');
        $many = [];
        for ($i = 0; $i < 41; $i++) {
            $many["V{$i}"] = 'x';
        }
        $this->patchJson("/api/v1/websites/{$website->id}/environment", ['variables' => $many])->assertJsonValidationErrors(['variables' => 'would have 51 environment variables with the variables of its project and of its storage']);
        $this->patchJson("/api/v1/websites/{$website->id}/environment", ['variables' => ['APP_DEBUG' => 'false']])->assertAccepted();

        // The bucket and the key of the website stay until the storage of the website is off.
        $this->deleteJson("/api/v1/storage-buckets/{$bucket->id}")->assertJsonValidationErrors(['storageBucket' => 'A website uses this bucket.']);
        $this->deleteJson("/api/v1/storage-keys/{$key->id}")->assertJsonValidationErrors(['storageKey' => 'A website uses this key.']);
        $this->patchJson("/api/v1/storage-keys/{$key->id}", ['grants' => [['bucketId' => $bucket->id, 'access' => 'read']]])->assertJsonValidationErrors(['grants' => 'key of a website']);
        $this->patchJson("/api/v1/storage-keys/{$key->id}", ['name' => 'Shop', 'grants' => [['bucketId' => $bucket->id, 'access' => 'write']]])->assertOk()->assertJsonPath('job', null);
        $this->getJson('/api/v1/storage-buckets')->assertJsonPath('data.0.websiteId', $website->id);
        $this->getJson("/api/v1/storage-keys/{$key->id}")->assertJsonPath('websiteId', $website->id);
    }

    public function test_turning_off_the_storage_removes_the_key_and_keeps_the_bucket(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = "/api/v1/websites/{$website->id}/storage";
        $this->deleteJson($url)->assertJsonValidationErrors(['website' => 'is off']);
        $on = $this->postJson($url, ['name' => 'shop-files'])->assertAccepted()->assertJsonPath('storage.bucket.name', 'shop-files');
        foreach ($on->json('jobs') as $job) {
            $this->finish($job['id']);
        }
        $key = StorageKey::where('website_id', $website->id)->sole();
        $this->assertSame('active', $key->status);

        $off = $this->deleteJson($url)->assertAccepted();
        $this->assertSame(['SetStorageKeys: Remove key Website shop.acme.example', 'SetRuntime: Remove storage variables'], self::jobs($off->json('jobs')));
        $this->assertSame($website->id, $off->json('jobs.1.websiteId'));
        $this->assertSame([null, 'removing'], [$key->fresh()->website_id, $key->fresh()->status]);
        $bucket = StorageBucket::where('name', 'shop-files')->sole();
        $this->assertNull($bucket->website_id);
        $this->assertSame([], StorageWebsites::variablesFor($website));
        $this->getJson($url)->assertOk()->assertJsonPath('storage.bucket', null)->assertJsonPath('storage.key', null)->assertJsonPath('storage.variables', []);
        // The removal of the key does not send SetRuntime again.
        $this->finish($off->json('jobs.0.id'));
        $this->assertNull(StorageKey::find($key->id));
        $this->assertSame(1, AgentJob::where(['action' => AgentAction::SetRuntime->value, 'website_id' => $website->id, 'title' => 'Apply storage variables'])->count());

        // The bucket is free for the website again: a new key, and no new bucket.
        $again = $this->postJson($url, ['bucketId' => $bucket->id])->assertAccepted()->assertJsonPath('storage.bucket.id', $bucket->id);
        $this->assertSame(['SetStorageKeys: Create key Website shop.acme.example'], self::jobs($again->json('jobs')));
        $this->assertSame(1, StorageBucket::count());
    }

    public function test_storage_refuses_static_websites_variables_with_the_storage_names_and_used_buckets(): void
    {
        $website = $this->site();
        $customer = $website->customer;
        $this->actingWith($this->user(Role::Owner, $customer));
        $static = $this->site($customer, 'static.acme.example', 'static');
        $this->postJson("/api/v1/websites/{$static->id}/storage")->assertJsonValidationErrors(['website' => 'A static website gets no environment variables']);

        $website->update(['environment' => ['AWS_REGION' => 'eu-west-1', 'S3_BUCKET' => 'x']]);
        $this->postJson("/api/v1/websites/{$website->id}/storage")->assertJsonValidationErrors(['website' => 'sets AWS_REGION, S3_BUCKET']);
        $many = [];
        for ($i = 0; $i < 42; $i++) {
            $many["V{$i}"] = 'x';
        }
        $website->update(['environment' => $many]);
        $this->postJson("/api/v1/websites/{$website->id}/storage")->assertJsonValidationErrors(['website' => 'the 9 variables of the storage']);
        $website->update(['environment' => null]);

        // Only a bucket of the customer that no website uses.
        $this->postJson("/api/v1/websites/{$website->id}/storage", ['bucketId' => 'nope'])->assertJsonValidationErrors('bucketId');
        $this->postJson("/api/v1/websites/{$website->id}/storage", ['bucketId' => 'nope', 'name' => 'shop-files'])->assertJsonValidationErrors('bucketId');
        $this->postJson("/api/v1/websites/{$website->id}/storage", ['name' => 'Shop Files'])->assertJsonValidationErrors('name');
        $other = $this->site($customer, 'blog.acme.example');
        $taken = $this->postJson("/api/v1/websites/{$other->id}/storage", ['name' => 'blog-files'])->assertAccepted();
        $this->postJson("/api/v1/websites/{$website->id}/storage", ['bucketId' => $taken->json('storage.bucket.id')])->assertJsonValidationErrors('bucketId');
        $foreign = $this->site($this->customer($this->plan(['features' => ['storage_buckets' => 3, 'storage_bytes' => 10 * self::GB]]), ['name' => 'Other', 'email' => 'o@example.com']), 'other.example');
        $this->actingWith($this->user(Role::Owner, $foreign->customer));
        $this->postJson("/api/v1/websites/{$foreign->id}/storage", ['bucketId' => $taken->json('storage.bucket.id')])->assertJsonValidationErrors('bucketId');
        // A different customer cannot see the website.
        $this->getJson("/api/v1/websites/{$website->id}/storage")->assertNotFound();

        // The plan limits apply as on the Storage page.
        $this->actingWith($this->user(Role::Owner, $customer));
        $customer->plan->update(['features' => ['storage_buckets' => 1, 'storage_bytes' => 10 * self::GB]]);
        $this->postJson("/api/v1/websites/{$website->id}/storage")->assertJsonValidationErrors(['name' => 'allows 1 bucket']);
    }

    // A change makes or removes a bucket and a key of the customer. It needs the websites scope
    // and the storage scope. A Collaborator changes the websites but only reads the storage.
    public function test_a_change_needs_the_websites_scope_and_the_storage_scope(): void
    {
        $website = $this->site();
        $customer = $website->customer;
        $url = "/api/v1/websites/{$website->id}/storage";
        $collaborator = TeamRole::Collaborator->scopes(Role::Owner);
        $this->assertContains('websites:write', $collaborator);
        $this->assertNotContains('storage:write', $collaborator);
        // An Operator changes the storage but only reads the websites.
        $operator = TeamRole::Operator->scopes(Role::Administrator);
        $this->assertContains('storage:write', $operator);
        $this->assertNotContains('websites:write', $operator);
        foreach ([['storage:write'], ['websites:write', 'storage:read'], $collaborator, $operator] as $scopes) {
            $this->actingWith($this->user(Role::Owner, $customer), $scopes);
            $this->postJson($url, ['name' => 'shop-files'])->assertForbidden();
            $this->deleteJson($url)->assertForbidden();
            $this->app['auth']->forgetGuards();
        }
        $this->assertSame(0, StorageBucket::count() + StorageKey::count());
        // The storage of the website is visible with the websites scope.
        $this->actingWith($this->user(Role::Owner, $customer), $collaborator);
        $this->getJson($url)->assertOk()->assertJsonPath('storage.bucket', null);
        $this->app['auth']->forgetGuards();

        // A member with a list of websites cannot change the buckets and the keys of the account.
        $member = $this->user(Role::Owner, $customer);
        $member->forceFill(['team_role' => TeamRole::Manager, 'limited_websites' => true])->save();
        $member->websites()->sync([$website->id]);
        $this->actingWith($member);
        $this->getJson($url)->assertOk();
        $this->postJson($url, ['name' => 'shop-files'])->assertForbidden()->assertJsonPath('message', fn (string $m) => str_contains($m, 'cannot change the storage of the account'));
        $this->deleteJson($url)->assertForbidden();
        $this->app['auth']->forgetGuards();

        // With the two scopes, the user can follow the jobs of the storage instance.
        $this->actingWith($this->user(Role::Owner, $customer), ['websites:write', 'storage:write']);
        $jobs = $this->postJson($url, ['name' => 'shop-files'])->assertAccepted()->json('jobs');
        foreach ($jobs as $job) {
            $this->getJson("/api/v1/jobs/{$job['id']}")->assertOk();
        }
        $this->app['auth']->forgetGuards();
        // A token with the websites scope or the mail scope only does not see them. A job of the
        // email also has a customer and no website, and the mail scope sees it.
        $mail = app(JobDispatcher::class)->dispatch($website->server, AgentAction::SetMailDomain, [], 'Add mail domain acme.example', customerId: $customer->id);
        foreach ([['websites:read'], ['mail:read']] as $scopes) {
            $this->actingWith($this->user(Role::Owner, $customer), $scopes);
            foreach ($jobs as $job) {
                $this->getJson("/api/v1/jobs/{$job['id']}")->assertNotFound();
            }
            $this->assertSame($scopes === ['mail:read'] ? [$mail->id] : [], array_column($this->getJson('/api/v1/jobs')->assertOk()->json('data'), 'id'));
            $this->app['auth']->forgetGuards();
        }
    }

    // A secret reference of the website is a variable of the website: it cannot have the name
    // of a storage variable.
    public function test_a_secret_reference_cannot_have_the_name_of_a_storage_variable(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = "/api/v1/websites/{$website->id}/storage";
        $vault = SecretAccount::create([
            'customer_id' => $website->customer_id, 'kind' => SecretAccount::VAULT, 'name' => 'Acme Vault', 'address' => 'https://vault.acme.example:8200',
            'credentials' => ['token' => 'hvs.good'], 'settings' => ['auth' => 'token', 'mount' => 'secret', 'authMount' => 'approle'],
        ]);
        $reference = fn (string $name) => ['references' => [$name => ['accountId' => $vault->id, 'path' => 'shop/production', 'key' => 'aws']]];

        $this->patchJson("/api/v1/websites/{$website->id}/secret-references", $reference('AWS_SECRET_ACCESS_KEY'))->assertAccepted();
        $this->postJson($url)->assertJsonValidationErrors(['website' => 'sets AWS_SECRET_ACCESS_KEY']);
        $this->patchJson("/api/v1/websites/{$website->id}/secret-references", ['references' => ['AWS_SECRET_ACCESS_KEY' => null]])->assertAccepted();

        // While the storage is on, a new reference cannot have such a name.
        $this->postJson($url)->assertAccepted();
        $this->patchJson("/api/v1/websites/{$website->id}/secret-references", $reference('AWS_BUCKET'))->assertJsonValidationErrors('references.AWS_BUCKET');
        $this->assertSame(0, SecretRef::where('website_id', $website->id)->count());
        $this->patchJson("/api/v1/websites/{$website->id}/secret-references", $reference('STRIPE_SECRET'))->assertAccepted();
    }

    // A preview that gets the variables of its website can get the names of the storage
    // variables there. The user cannot change them on the preview, so the storage variables
    // replace them, as they replace the variables of the project.
    public function test_a_preview_that_gets_the_variables_of_its_website_can_turn_on_its_storage(): void
    {
        $website = $this->site();
        $website->update(['environment' => ['AWS_BUCKET' => 'live-files']]);
        $preview = $this->site($website->customer, 'pr-7.preview.acme.example');
        $preview->update(['environment' => ['AWS_BUCKET' => 'live-files']]);
        Preview::create(['website_id' => $website->id, 'preview_website_id' => $preview->id, 'number' => 7, 'branch' => 'feature']);
        $source = $website->gitSource()->create([
            'repository' => 'https://git.acme.example/shop.git', 'branch' => 'main', 'build_commands' => [], 'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITest test',
            'private_key' => 'unused-private-key', 'secrets' => [], 'preview_environment' => false,
        ] + GitSource::newWebhook());
        $this->actingWith($this->user(Role::Owner, $website->customer));

        // With the setting off, the variables of the preview are for the user.
        $this->postJson("/api/v1/websites/{$preview->id}/storage")->assertJsonValidationErrors(['website' => 'sets AWS_BUCKET']);
        $source->update(['preview_environment' => true]);
        $this->postJson("/api/v1/websites/{$preview->id}/storage", ['name' => 'preview-files'])->assertAccepted();
        // The website itself still cannot have them.
        $this->postJson("/api/v1/websites/{$website->id}/storage")->assertJsonValidationErrors(['website' => 'sets AWS_BUCKET']);
    }

    // The panel removes the key at the start of a removal. While the removal runs, the storage
    // cannot turn on. A key that the website got before DeleteWebsite ends goes with the website.
    public function test_the_storage_cannot_turn_on_while_the_website_is_removed(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = "/api/v1/websites/{$website->id}/storage";
        $removal = app(WebsiteRemoval::class)->start($website);
        $this->assertSame(AgentAction::DeleteWebsite, $removal->action);
        $this->assertTrue(WebsiteRemoval::running($website));
        $this->postJson($url)->assertJsonValidationErrors(['website' => 'The panel removes this website']);
        $this->assertSame(0, StorageBucket::count() + StorageKey::count());

        // The DeleteWebsite of a move removes only the old copy of the website.
        $removal->update(['payload' => [...$removal->payload, 'moved' => true]]);
        $this->assertFalse(WebsiteRemoval::running($website));
        foreach ($this->postJson($url, ['name' => 'shop-files'])->assertAccepted()->json('jobs') as $job) {
            $this->finish($job['id']);
        }
        $key = StorageKey::where('website_id', $website->id)->sole();
        $this->assertSame('active', $key->status);
        // A key that the removal did not find at its start.
        $removal->update(['payload' => array_diff_key($removal->payload, ['moved' => true])]);
        $this->finish($removal->id);
        $this->assertNull(Website::find($website->id));
        $this->assertSame([null, 'removing'], [$key->fresh()->website_id, $key->fresh()->status]);
        $this->assertNull(StorageBucket::where('name', 'shop-files')->sole()->website_id);
        $this->assertSame('Remove key Website shop.acme.example', AgentJob::where('action', AgentAction::SetStorageKeys->value)->latest('id')->first()->title);
    }

    // The variables of the project and of the environment of the website count in the limit
    // with the storage variables. A storage variable replaces a shared variable with its name.
    public function test_the_variables_of_the_project_count_with_the_storage_variables(): void
    {
        $website = $this->site();
        $project = Project::forceCreate(['customer_id' => $website->customer_id, 'name' => 'Shop', 'environment' => ['AWS_REGION' => 'eu-west-1']]);
        $names = fn (int $n) => array_fill_keys(array_map(fn (int $i) => "P{$i}", range(1, $n)), 'x');
        $environment = ProjectEnvironment::forceCreate(['project_id' => $project->id, 'name' => 'production', 'environment' => $names(42)]);
        $website->forceFill(['project_environment_id' => $environment->id])->save();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $url = "/api/v1/websites/{$website->id}/storage";

        // 43 shared variables and 8 new names of the storage: 51.
        $this->postJson($url)->assertJsonValidationErrors(['website' => 'with the variables of its project and the 9 variables of the storage']);
        $environment->update(['environment' => $names(41)]);
        $jobs = $this->postJson($url)->assertAccepted()->json('jobs');
        $this->finish($jobs[3]['id']);
        $runtime = AgentJob::where(['action' => AgentAction::SetRuntime->value, 'website_id' => $website->id])->sole();
        Http::fake([self::AGENT.'*' => Http::response(['jobId' => $runtime->id])]);
        (new SendJobToAgent($runtime->id))->handle(app(AgentClient::class));
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/SetRuntime') && count((array) $r['website']['environment']) === 50
            && ((array) $r['website']['environment'])['AWS_REGION'] === 'us-east-1');

        // A new shared variable would give the website 51 variables.
        $this->patchJson("/api/v1/projects/{$project->id}/environment", ['variables' => ['EXTRA' => 'x']])
            ->assertJsonValidationErrors(['variables' => 'would have 51 environment variables with the variables of its project and of its storage']);
    }

    public function test_the_websites_lose_the_variables_when_their_storage_instance_goes(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        foreach ($this->postJson("/api/v1/websites/{$website->id}/storage", ['name' => 'shop-files'])->assertAccepted()->json('jobs') as $job) {
            $this->finish($job['id']);
        }
        $instance = StorageInstance::sole();

        $this->actingWith($this->user());
        $this->finish($this->deleteJson("/api/v1/storage-instances/{$instance->id}")->assertAccepted()->json('job.id'));
        $this->assertNull(StorageInstance::find($instance->id));
        $this->assertSame(1, AgentJob::where(['action' => AgentAction::SetRuntime->value, 'website_id' => $website->id, 'title' => 'Remove storage variables'])->count());
        $this->assertSame([], StorageWebsites::variablesFor($website->fresh()));
    }

    // Each removal of a website starts in WebsiteRemoval, also the removal of a preview when its
    // pull request closes. The key of the website goes there.
    public function test_each_removal_path_removes_the_key_of_the_website(): void
    {
        $website = $this->site(null, 'pr-12.preview.acme.example');
        $this->actingWith($this->user(Role::Owner, $website->customer));
        foreach ($this->postJson("/api/v1/websites/{$website->id}/storage", ['name' => 'preview-files'])->assertAccepted()->json('jobs') as $job) {
            $this->finish($job['id']);
        }
        $key = StorageKey::where('website_id', $website->id)->sole();
        $this->assertSame('active', $key->status);

        app(WebsiteRemoval::class)->start($website);
        $this->assertSame([null, 'removing'], [$key->fresh()->website_id, $key->fresh()->status]);
        $this->assertFalse(StorageWebsites::on($website));
    }

    public function test_a_removed_website_loses_its_key_and_its_bucket_stays(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $on = $this->postJson("/api/v1/websites/{$website->id}/storage", ['name' => 'shop-files'])->assertAccepted();
        foreach ($on->json('jobs') as $job) {
            $this->finish($job['id']);
        }
        $key = StorageKey::where('website_id', $website->id)->sole();

        $this->deleteJson("/api/v1/websites/{$website->id}")->assertAccepted();
        $this->assertSame([null, 'removing'], [$key->fresh()->website_id, $key->fresh()->status]);
        $this->assertNull(StorageBucket::where('name', 'shop-files')->sole()->website_id);
        $this->assertSame('Remove key Website shop.acme.example', AgentJob::where('action', AgentAction::SetStorageKeys->value)->latest('id')->first()->title);

        // In a storage instance that failed, the key stays as a key of the customer.
        $second = $this->site($website->customer, 'blog.acme.example');
        $more = $this->postJson("/api/v1/websites/{$second->id}/storage", ['bucketId' => StorageBucket::where('name', 'shop-files')->sole()->id])->assertAccepted();
        $this->finish($more->json('jobs.0.id'));
        StorageInstance::query()->update(['status' => 'failed']);
        $this->deleteJson("/api/v1/websites/{$second->id}")->assertAccepted();
        $kept = StorageKey::where('name', 'Website blog.acme.example')->sole();
        $this->assertSame([null, 'active'], [$kept->website_id, $kept->status]);
    }
}
