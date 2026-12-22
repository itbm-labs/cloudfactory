<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\TeamRole;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\DatabaseServer;
use App\Models\GitSource;
use App\Models\Image;
use App\Models\Network;
use App\Models\NetworkMember;
use App\Models\Plan;
use App\Models\Preview;
use App\Models\Project;
use App\Models\Release;
use App\Models\Server;
use App\Models\StackMember;
use App\Models\StorageBucket;
use App\Models\StorageInstance;
use App\Models\User;
use App\Models\Website;
use App\Services\Networks;
use App\Services\Projects\Variables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\GitHub;
use Tests\TestCase;

/**
 * Stacks (docs/stacks.md): a stack file makes or changes the websites, the database servers and
 * the network of one project of one customer in one step.
 */
class StackTest extends TestCase
{
    use GitHub;

    private Plan $business;

    private Customer $acme;

    private Customer $bravo;

    private Server $web;

    private Image $php;

    private Image $node;

    private Image $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = $this->plan(['networks' => 3, 'database_servers' => 6, 'features' => ['container_images' => true]]);
        $this->acme = $this->customer($this->business);
        $this->bravo = $this->customer($this->business, ['name' => 'Bravo Ltd', 'email' => 'it@bravo.example']);
        $this->web = $this->server(['name' => 'web-1', 'agent_url' => 'https://203.0.113.1:7443', 'mesh_public_key' => base64_encode(hash('sha256', 'web-1', true)),
            'mesh_networks' => true, 'mesh_websites' => true, 'database_engines' => ['mariadb', 'postgresql', 'valkey']]);
        $this->php = $this->image();
        $this->node = $this->image(['name' => 'Node.js 24', 'family' => 'node', 'php_version' => null, 'runtime_version' => '24', 'reference' => 'ghcr.io/cloudfactory/node24', 'tag' => '24.0.0-1']);
        $this->worker = $this->customerImage($this->acme, 'shop-worker');
    }

    private function customerImage(Customer $customer, string $name): Image
    {
        return $this->image(['name' => $name, 'family' => 'custom', 'custom' => true, 'customer_id' => $customer->id, 'php_version' => null,
            'reference' => 'registry.example.com/'.$customer->id.'/'.$name, 'tag' => '1.0', 'container_port' => 8080]);
    }

    /** The example of docs/stacks.md: a shop with a public website, a private API, a worker and two database servers. */
    private static function shop(): array
    {
        return [
            '$schema' => 'https://github.com/itbm-labs/cloudfactory/blob/main/schema/stack.schema.json',
            'network' => 'shop',
            'websites' => [
                'storefront' => [
                    'kind' => 'public',
                    'domain' => 'shop.example.com',
                    'runtime' => ['family' => 'frankenphp', 'version' => '8.4'],
                    'application' => 'Laravel',
                    'documentRoot' => 'public',
                    'git' => [
                        'repository' => 'git@github.com:example/shop.git',
                        'branch' => 'main',
                        'webDirectory' => 'public',
                        'trigger' => 'webhook',
                        'buildCommands' => ['composer install --no-dev --optimize-autoloader', 'npm ci', 'npm run build'],
                        'migrationCommand' => 'php artisan migrate --force',
                    ],
                    'environment' => [
                        'APP_ENV' => 'production',
                        'APP_KEY' => 'base64:c2hvcC1kZW1vLWtleS1yZXBsYWNlLW1lLW5vdy0xMjM=',
                        'DB_CONNECTION' => 'mariadb',
                        'DB_HOST' => '${shop-db.host}',
                        'DB_PORT' => '${shop-db.port}',
                        'DB_DATABASE' => 'shop',
                        'DB_USERNAME' => 'shop',
                        'DB_PASSWORD' => 's3cret-Value-1',
                        'REDIS_HOST' => '${shop-cache.host}',
                        'REDIS_PORT' => '${shop-cache.port}',
                        'CATALOGUE_URL' => 'http://${catalogue.host}:${catalogue.port}/v1',
                    ],
                ],
                'catalogue' => [
                    'kind' => 'private',
                    'runtime' => ['family' => 'node', 'version' => '24'],
                    'command' => 'node server.js',
                    'installCommand' => 'npm ci --omit=dev',
                    'git' => ['repository' => 'https://github.com/example/catalogue.git', 'branch' => 'main', 'trigger' => 'webhook', 'buildCommands' => ['npm run build']],
                    'environment' => [
                        'NODE_ENV' => 'production',
                        'DATABASE_URL' => 'mysql://catalogue:s3cret-Value-2@${shop-db.host}:${shop-db.port}/catalogue',
                    ],
                ],
                'queue' => [
                    'kind' => 'worker',
                    'image' => 'shop-worker',
                    'command' => 'php artisan queue:work --tries=3',
                    'environment' => [
                        'APP_KEY' => 'base64:c2hvcC1kZW1vLWtleS1yZXBsYWNlLW1lLW5vdy0xMjM=',
                        'DB_HOST' => '${shop-db.host}',
                        'DB_PORT' => '${shop-db.port}',
                        'DB_PASSWORD' => 's3cret-Value-1',
                        'REDIS_HOST' => '${shop-cache.host}',
                        'REDIS_PORT' => '${shop-cache.port}',
                    ],
                ],
            ],
            'databaseServers' => [
                'shop-db' => ['engine' => 'mariadb'],
                'shop-cache' => ['engine' => 'valkey'],
            ],
        ];
    }

    /** A small file: one public website with no references. */
    private static function blog(array $environment = ['APP_ENV' => 'production']): array
    {
        return ['websites' => ['blog' => ['kind' => 'public', 'domain' => 'blog.example.com', 'runtime' => ['family' => 'frankenphp', 'version' => '8.4'], 'environment' => $environment]]];
    }

    private function owner(Customer $customer, array $scopes = ['*']): User
    {
        $this->app['auth']->forgetGuards();

        return $this->actingWith($this->user(Role::Owner, $customer), $scopes);
    }

    private function apply(array $stack, array $body = []): TestResponse
    {
        return $this->postJson('/api/v1/stacks', $body + ['project' => 'Shop', 'stack' => $stack]);
    }

    private function preview(array $stack, array $body = []): TestResponse
    {
        return $this->postJson('/api/v1/stacks/preview', $body + ['project' => 'Shop', 'stack' => $stack]);
    }

    private function project(Customer $customer, string $name = 'Shop'): Project
    {
        return Project::where(['customer_id' => $customer->id, 'name' => $name])->firstOrFail();
    }

    private function member(Customer $customer, string $type, string $name): Website|DatabaseServer|Network|null
    {
        return StackMember::where(['project_id' => $this->project($customer)->id, 'type' => $type, 'name' => $name])->first()?->resource();
    }

    /** The number of rows in the tables that an apply writes. */
    private static function rows(): array
    {
        return collect(['projects', 'project_environments', 'websites', 'domains', 'networks', 'network_members', 'database_servers', 'stack_members', 'git_sources', 'agent_jobs', 'audit_entries'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
    }

    public function test_an_owner_applies_a_stack_to_its_own_account(): void
    {
        $owner = $this->owner($this->acme);

        $answer = $this->apply(self::shop())->assertStatus(202)
            ->assertJsonPath('project.name', 'Shop')->assertJsonPath('project.customerId', $this->acme->id)
            ->assertJsonPath('project.stack.members', 6)->assertJsonPath('plan.valid', true)
            ->assertJsonPath('plan.counts', ['add' => 6, 'change' => 0, 'unchanged' => 0, 'retry' => 0, 'remove' => 0, 'keep' => 0])
            ->assertJsonPath('plan.project.action', 'add')->assertJsonPath('plan.environment', ['id' => null, 'name' => 'production', 'action' => 'add'])
            ->json();
        // The order of the work: the network, the database servers, then the websites.
        $this->assertSame([['network', 'shop'], ['databaseServer', 'shop-db'], ['databaseServer', 'shop-cache'], ['website', 'storefront'], ['website', 'catalogue'], ['website', 'queue']],
            array_map(fn (array $m) => [$m['type'], $m['name']], $answer['plan']['members']));
        $this->assertSame(['SetDatabaseServer', 'SetDatabaseServer', 'CreateWebsite', 'CreateWebsite', 'CreateWebsite'], array_column($answer['jobs'], 'action'));
        $this->assertSame(['Create database server shop-db', 'Create database server shop-cache'], array_slice(array_column($answer['jobs'], 'title'), 0, 2));

        $project = $this->project($this->acme);
        $this->assertSame(['production'], $project->environments()->pluck('name')->all());
        $environment = $project->environments()->first();
        $this->assertSame(6, StackMember::where('project_id', $project->id)->count());
        $storefront = $this->member($this->acme, 'website', 'storefront');
        $catalogue = $this->member($this->acme, 'website', 'catalogue');
        $queue = $this->member($this->acme, 'website', 'queue');
        $db = $this->member($this->acme, 'databaseServer', 'shop-db');
        $cache = $this->member($this->acme, 'databaseServer', 'shop-cache');
        $network = $this->member($this->acme, 'network', 'shop');
        $this->assertSame(['shop.example.com', 'public', $this->php->id, 'Laravel'], [$storefront->name, $storefront->kind, $storefront->image_id, $storefront->application]);
        $this->assertSame(['private', $this->node->id, 'node server.js', 'npm ci --omit=dev'], [$catalogue->kind, $catalogue->image_id, $catalogue->command, $catalogue->install_command]);
        $this->assertMatchesRegularExpression('/^catalogu-[a-z0-9]{4}\.internal$/', $catalogue->name);
        $this->assertSame(['worker', $this->worker->id, 'php artisan queue:work --tries=3'], [$queue->kind, $queue->image_id, $queue->command]);
        $this->assertSame(['shop-db', 'mariadb', 3306, $this->web->id], [$db->name, $db->engine, $db->port, $db->server_id]);
        $this->assertSame(['shop-cache', 'valkey'], [$cache->name, $cache->engine]);
        foreach ([$storefront, $catalogue, $queue, $db, $cache] as $member) {
            $this->assertSame($environment->id, $member->project_environment_id);
            $this->assertSame($this->acme->id, $member->customer_id);
            $column = $member instanceof Website ? 'website_id' : 'database_server_id';
            $this->assertTrue(NetworkMember::where(['network_id' => $network->id, $column => $member->id])->exists());
        }
        $this->assertFalse($network->is_default);
        // The Git settings, with no deploy: the first deploy starts by the existing paths.
        $source = GitSource::where('website_id', $storefront->id)->firstOrFail();
        $this->assertSame(['git@github.com:example/shop.git', 'main', 'public', 'webhook', 'php artisan migrate --force'], [$source->repository, $source->branch, $source->web_directory, $source->trigger, $source->migration_command]);
        $this->assertSame(3, count($source->build_commands));
        $this->assertSame(0, Release::count());
        $this->assertFalse(AgentJob::where('action', AgentAction::Deploy->value)->exists());
        // The project answer has the name of each member in the stack.
        $this->getJson("/api/v1/projects/{$project->id}")->assertOk()
            ->assertJsonPath('environments.0.databaseServers.0.stackMember', 'shop-cache')
            ->assertJsonPath('environments.0.websites.0.stackMember', 'catalogue');
        $this->assertTrue(AuditEntry::where(['action' => 'Applied stack', 'user_id' => $owner->id])->where('target', 'like', 'Shop (production): added shop, shop-db%')->exists());
        $this->assertSame(3, AuditEntry::where('action', 'Created website')->count());
    }

    public function test_the_customer_is_the_own_account_or_a_customer_that_the_user_controls(): void
    {
        // An owner uses its own account only.
        $this->owner($this->acme);
        $this->apply(self::blog(), ['customerId' => $this->bravo->id])->assertJsonValidationErrors(['customerId' => 'Select a customer that you control.']);
        $this->preview(self::blog(), ['customerId' => $this->bravo->id])->assertJsonValidationErrors('customerId');
        $this->assertSame(0, Project::count());

        // A reseller selects only its own customers.
        $reseller = $this->customer($this->business, ['name' => 'Northwind', 'email' => 'ops@northwind.example', 'role' => 'reseller']);
        $harbour = $this->customer($this->business, ['name' => 'Harbour Books', 'email' => 'it@harbour.example', 'reseller_id' => $reseller->id]);
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Reseller, $reseller));
        $this->apply(self::blog(), ['customerId' => $harbour->id])->assertStatus(202)->assertJsonPath('project.customerId', $harbour->id);
        $this->assertSame($harbour->id, Website::where('name', 'blog.example.com')->value('customer_id'));
        $this->apply(['websites' => ['other' => ['kind' => 'private', 'runtime' => ['family' => 'node', 'version' => '24']]]], ['customerId' => $this->bravo->id])
            ->assertJsonValidationErrors('customerId');
        $this->assertFalse(Project::where('customer_id', $this->bravo->id)->exists());

        // An administrator selects each customer, and has no own account.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        $this->apply(['websites' => ['other' => ['kind' => 'private', 'runtime' => ['family' => 'node', 'version' => '24']]]])->assertJsonValidationErrors('customerId');
        $this->apply(['websites' => ['other' => ['kind' => 'private', 'runtime' => ['family' => 'node', 'version' => '24']]]], ['customerId' => $this->bravo->id])
            ->assertStatus(202)->assertJsonPath('project.customerId', $this->bravo->id);
        $this->assertSame(1, Website::where('customer_id', $this->bravo->id)->count());
    }

    public function test_a_member_with_a_list_of_websites_and_tokens_without_the_scopes_are_refused(): void
    {
        $owner = $this->owner($this->acme);
        $this->apply(self::shop())->assertStatus(202);
        $project = $this->project($this->acme);
        $storefront = $this->member($this->acme, 'website', 'storefront');

        // A member with a list of websites cannot use stacks.
        $member = $this->user(Role::Owner, $this->acme);
        $member->forceFill(['team_role' => TeamRole::Collaborator, 'limited_websites' => true])->save();
        $member->websites()->sync([$storefront->id]);
        $this->app['auth']->forgetGuards();
        $this->actingWith($member);
        $this->preview(self::blog())->assertForbidden();
        $this->apply(self::blog())->assertForbidden();
        $this->getJson("/api/v1/projects/{$project->id}/stack")->assertForbidden();

        // The routes need websites:write (websites:read for GET).
        $this->app['auth']->forgetGuards();
        $this->actingWith($owner, ['websites:read']);
        $this->getJson("/api/v1/projects/{$project->id}/stack")->assertOk();
        $this->preview(self::blog())->assertForbidden();
        $this->apply(self::blog())->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingWith($owner, ['databases:write']);
        $this->apply(self::shop())->assertForbidden();

        // Database servers and named networks need databases:write too.
        $this->app['auth']->forgetGuards();
        $this->actingWith($owner, ['websites:write']);
        $this->preview(['databaseServers' => ['cache' => ['engine' => 'valkey']]], ['project' => 'Other'])->assertForbidden()
            ->assertJsonPath('message', 'The token does not have the databases:write scope.');
        $this->apply(['network' => 'blog'] + self::blog(), ['project' => 'Blog'])->assertForbidden();
        $this->apply(self::blog(), ['project' => 'Blog'])->assertStatus(202);
        // A prune that removes a database server of the stack.
        $file = self::shop();
        unset($file['databaseServers'], $file['network']);
        $file['websites']['storefront']['environment'] = ['APP_ENV' => 'production'];
        unset($file['websites']['catalogue']['environment']['DATABASE_URL']);
        unset($file['websites']['queue']['environment']);
        // A file with no network takes the members out of the network of the previous file, also
        // without prune. PATCH /v1/networks/{id} needs databases:write for this, so the stack does.
        $network = $this->member($this->acme, 'network', 'shop');
        $this->preview($file)->assertForbidden()->assertJsonPath('message', 'The token does not have the databases:write scope.');
        $this->apply($file)->assertForbidden();
        $this->patchJson("/api/v1/networks/{$network->id}", ['websiteIds' => []])->assertForbidden();
        $this->assertTrue(NetworkMember::where(['network_id' => $network->id, 'website_id' => $storefront->id])->exists());
        $this->apply($file, ['prune' => true])->assertForbidden();
        $this->assertSame(DatabaseServer::STARTING, $this->member($this->acme, 'databaseServer', 'shop-db')->status);
        // With databases:write, the members leave the network.
        $this->app['auth']->forgetGuards();
        $this->actingWith($owner, ['websites:write', 'databases:write']);
        $this->apply($file)->assertSuccessful();
        $this->assertFalse(NetworkMember::where(['network_id' => $network->id, 'website_id' => $storefront->id])->exists());
    }

    public function test_names_resolve_only_in_the_selected_customer(): void
    {
        // Bravo has a project, a network, a database server and a container image with the
        // names of the file of Acme.
        $bravoSite = $this->website($this->bravo, $this->web, $this->php, 'bravo.example');
        $bravoProject = Project::create(['customer_id' => $this->bravo->id, 'name' => 'Shop']);
        $bravoProject->environments()->create(['name' => 'production']);
        $bravoNetwork = Network::create(['customer_id' => $this->bravo->id, 'name' => 'shop', 'is_default' => false]);
        NetworkMember::create(['network_id' => $bravoNetwork->id, 'website_id' => $bravoSite->id]);
        $bravoServer = $this->databaseServerOf($bravoSite, 'mariadb', ['name' => 'shop-db']);
        $this->customerImage($this->bravo, 'shop-worker');
        $this->customerImage($this->bravo, 'bravo-only-image');
        $this->travel(5)->minutes();
        $before = [$bravoProject->fresh()->updated_at, $bravoNetwork->fresh()->updated_at, $bravoServer->fresh()->updated_at];

        $this->owner($this->acme);
        $this->apply(self::shop())->assertStatus(202);
        $project = $this->project($this->acme);
        $this->assertNotSame($bravoProject->id, $project->id);
        $network = $this->member($this->acme, 'network', 'shop');
        $this->assertSame($this->acme->id, $network->customer_id);
        $this->assertSame($this->acme->id, $this->member($this->acme, 'databaseServer', 'shop-db')->customer_id);
        $this->assertSame($this->worker->id, $this->member($this->acme, 'website', 'queue')->image_id);
        // The rows of Bravo do not change.
        $this->assertEquals($before, [$bravoProject->fresh()->updated_at, $bravoNetwork->fresh()->updated_at, $bravoServer->fresh()->updated_at]);
        $this->assertSame([$bravoSite->id], NetworkMember::where('network_id', $bravoNetwork->id)->pluck('website_id')->all());
        $this->assertNull($bravoProject->fresh()->stack_source);
        $this->assertSame(0, StackMember::where('project_id', $bravoProject->id)->count());

        // A container image of a different customer is not found.
        $file = self::blog();
        $file['websites']['blog'] = ['kind' => 'worker', 'image' => 'bravo-only-image', 'command' => 'run'];
        $this->apply($file, ['project' => 'Other'])->assertJsonValidationErrors(['websites.blog.image' => 'The customer has no container image with the name bravo-only-image.']);
    }

    public function test_a_domain_of_a_different_customer_or_a_hand_made_database_server_is_refused(): void
    {
        $bravoSite = $this->website($this->bravo, $this->web, $this->php, 'shop.example.com');
        $handMade = $this->databaseServerOf($this->website($this->acme, $this->web, $this->php, 'acme.example'), 'mariadb', ['name' => 'shop-db']);
        $this->owner($this->acme);
        $before = self::rows();

        $this->apply(self::shop())->assertStatus(422)->assertJsonValidationErrors([
            'websites.storefront.domain' => 'This domain is in use.',
            'databaseServers.shop-db' => 'This customer has a database server with the name shop-db that the stack did not make. Use a different name.',
        ]);
        $this->assertSame($before, self::rows());
        $this->assertSame([$this->bravo->id, 'shop.example.com'], [$bravoSite->fresh()->customer_id, $bravoSite->fresh()->name]);
        $this->assertSame(['shop.example.com'], $bravoSite->domains()->pluck('name')->all());
        $this->assertSame(0, StackMember::where('database_server_id', $handMade->id)->count());
    }

    /** @return array<string, array{0: callable(array): array, 1: string}> */
    public static function badValues(): array
    {
        return [
            'a name that the agent uses' => [fn (array $f) => self::set($f, 'websites.storefront.environment.PORT', '8080'), 'websites.storefront.environment.PORT'],
            'a value with a line feed' => [fn (array $f) => self::set($f, 'websites.storefront.environment.APP_ENV', "a\nb"), 'websites.storefront.environment.APP_ENV'],
            'a value of 4097 bytes' => [fn (array $f) => self::set($f, 'websites.storefront.environment.APP_ENV', str_repeat('a', 4097)), 'websites.storefront.environment.APP_ENV'],
            'a command with a line feed' => [fn (array $f) => self::set($f, 'websites.queue.command', "run\nrm"), 'websites.queue.command'],
            'a branch with two dots' => [fn (array $f) => self::set($f, 'websites.storefront.git.branch', 'a..b'), 'websites.storefront.git.branch'],
            'a repository with a password' => [fn (array $f) => self::set($f, 'websites.storefront.git.repository', 'https://user:pw@github.com/example/shop.git'), 'websites.storefront.git.repository'],
            'a domain in upper case' => [fn (array $f) => self::set($f, 'websites.storefront.domain', 'Shop.example.com'), 'websites.storefront.domain'],
            'a document root outside /app' => [fn (array $f) => self::set($f, 'websites.storefront.documentRoot', '../x'), 'websites.storefront.documentRoot'],
            'a build command list that is too long' => [fn (array $f) => self::set($f, 'websites.storefront.git.buildCommands', array_fill(0, 11, 'make')), 'websites.storefront.git.buildCommands'],
            'an unknown trigger' => [fn (array $f) => self::set($f, 'websites.storefront.git.trigger', 'push'), 'websites.storefront.git.trigger'],
            'a member name in upper case' => [fn (array $f) => self::set($f, 'websites.Admin', ['kind' => 'private', 'runtime' => ['family' => 'node', 'version' => '24']]), 'websites.Admin'],
            'a member name with a final line feed' => [fn (array $f) => self::set($f, "databaseServers.shop-db\n", ['engine' => 'mariadb']), "databaseServers.shop-db\n"],
            'a reserved database server name' => [fn (array $f) => self::set($f, 'databaseServers.mariadb', ['engine' => 'mariadb']), 'databaseServers.mariadb'],
            'a reserved database server name with a final line feed' => [fn (array $f) => self::set($f, "databaseServers.mariadb\n", ['engine' => 'mariadb']), "databaseServers.mariadb\n"],
            'an unknown engine' => [fn (array $f) => self::set($f, 'databaseServers.shop-db.engine', 'oracle'), 'databaseServers.shop-db.engine'],
            'a version of a built-in engine' => [fn (array $f) => self::set($f, 'databaseServers.shop-db.version', '11'), 'databaseServers.shop-db.version'],
            'the network default' => [fn (array $f) => self::set($f, 'network', 'default'), 'network'],
            'a network name with a final line feed' => [fn (array $f) => self::set($f, 'network', "shop\n"), 'network'],
            'a runtime family with a final line feed' => [fn (array $f) => self::set($f, 'websites.storefront.runtime.family', "frankenphp\n"), 'websites.storefront.runtime.family'],
            'a runtime that the panel does not have' => [fn (array $f) => self::set($f, 'websites.storefront.runtime.version', '9.9'), 'websites.storefront.runtime'],
            'a public website with no domain' => [fn (array $f) => self::set($f, 'websites.storefront.domain', null), 'websites.storefront.domain'],
            'a worker with no command' => [fn (array $f) => self::set($f, 'websites.queue.command', null), 'websites.queue.command'],
            'a start command of a PHP website' => [fn (array $f) => self::set($f, 'websites.storefront.command', 'php server.php'), 'websites.storefront.command'],
            'runtime and image' => [fn (array $f) => self::set($f, 'websites.queue.runtime', ['family' => 'node', 'version' => '24']), 'websites.queue'],
            'a plan that the owner cannot select' => [fn (array $f) => self::set($f, 'websites.storefront.plan', 'Agency'), 'websites.storefront.plan'],
        ];
    }

    /** The file with the value at the path, or with no value at the path for null. */
    private static function set(array $file, string $path, mixed $value): array
    {
        $parts = explode('.', $path);
        $last = array_pop($parts);
        $node = &$file;
        foreach ($parts as $part) {
            $node = &$node[$part];
        }
        if ($value === null) {
            unset($node[$last]);
        } else {
            $node[$last] = $value;
        }

        return $file;
    }

    #[DataProvider('badValues')]
    public function test_each_value_goes_through_the_input_rules_before_anything_is_made(callable $change, string $path): void
    {
        $this->plan(['name' => 'Agency']);
        $this->owner($this->acme);
        $before = self::rows();
        $answer = $this->apply($change(self::shop()))->assertStatus(422)->assertJsonValidationErrors([$path]);
        $this->assertSame($before, self::rows());
        Queue::assertNothingPushed();
        // The messages do not repeat a value of a variable.
        $this->assertStringNotContainsString('s3cret', $answer->getContent());
    }

    public function test_unknown_fields_are_errors_and_all_errors_come_in_one_answer(): void
    {
        $this->owner($this->acme);
        $file = self::shop();
        $file['project'] = 'Other';
        $file['websites']['storefront']['ports'] = [80];
        $file['websites']['catalogue']['environment']['DB_HOST'] = '${nope.host}';
        $file['databaseServers']['shop-cache']['engine'] = 'memcached';

        $answer = $this->apply($file)->assertStatus(422)->assertJsonPath('message', 'The stack file has 4 errors.')->json('errors');
        $this->assertSame(['The stack file has no field project. Remove it.'], $answer['stack']);
        $this->assertSame(['The stack file has no field ports. Remove it.'], $answer['websites.storefront.ports']);
        $this->assertSame(['The value refers to the member nope. The stack has no website or database server with this name.'], $answer['websites.catalogue.environment.DB_HOST']);
        $this->assertArrayHasKey('databaseServers.shop-cache.engine', $answer);
        // The preview gives the same errors with 200.
        $this->preview($file)->assertOk()->assertJsonPath('valid', false)->assertJsonPath('errors', fn (array $errors) => $errors['websites.storefront.ports'] === ['The stack file has no field ports. Remove it.']);
        // A file that is not a JSON object.
        $this->apply([['kind' => 'public']])->assertJsonValidationErrors(['stack' => 'Send the stack file as a JSON object.']);
        $this->apply(['network' => 'shop'])->assertJsonValidationErrors(['stack' => 'Add a website or a database server to the stack file.']);
        $this->assertSame(0, Project::count());
    }

    public function test_a_number_that_is_too_large_does_not_turn_off_the_size_limit(): void
    {
        $this->owner($this->acme);
        // The test client cannot encode 1e400, so the body is raw JSON.
        $send = fn (string $uri, string $stack) => $this->call('POST', $uri, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            '{"project":"Shop","stack":'.$stack.'}');
        // json_decode() gives INF for 1e400, and json_encode() cannot encode INF.
        $websites = json_encode(self::blog()['websites']);
        $send('/api/v1/stacks/preview', '{"$schema":1e400,"websites":'.$websites.'}')->assertOk()
            ->assertJsonPath('valid', false)->assertJsonPath('errors', ['stack' => ['The stack file has a number that is too large.']]);
        $send('/api/v1/stacks', '{"$schema":1e400,"websites":'.$websites.'}')->assertStatus(422)
            ->assertJsonValidationErrors(['stack' => 'The stack file has a number that is too large.']);
        // The panel measures the body before it reads the file: 40000 unknown fields give one error.
        $fields = implode(',', array_map(fn (int $i) => "\"field{$i}\":\"".str_repeat('x', 20).'"', range(1, 40000)));
        $answer = $send('/api/v1/stacks/preview', '{"$schema":1e400,"websites":{"blog":{'.$fields.'}}}')->assertStatus(422)
            ->assertJsonValidationErrors(['stack' => 'The request is larger than 512 KiB. A stack file can have 256 KiB.']);
        $this->assertSame(['stack'], array_keys($answer->json('errors')));
        $send('/api/v1/stacks', '{"websites":{"blog":{'.$fields.'}}}')->assertStatus(422)->assertJsonValidationErrors('stack');
        $this->assertSame(0, Project::count());
    }

    public function test_the_plan_limits_count_the_whole_file_and_nothing_is_made(): void
    {
        $this->owner($this->acme);
        $this->business->update(['websites' => 3]);
        $this->website($this->acme, $this->web, $this->php, 'acme.example');
        $before = self::rows();
        $this->apply(self::shop())->assertStatus(422)->assertJsonValidationErrors(['websites' => 'The Business plan allows 3 websites.']);
        $this->assertSame($before, self::rows());
        Queue::assertNothingPushed();

        $this->business->update(['websites' => 10, 'networks' => 0, 'database_servers' => 1]);
        $answer = $this->apply(self::shop())->assertStatus(422)->json('errors');
        $this->assertSame(['The Business plan does not include named networks. Ask your provider for a different plan.'], $answer['network']);
        $this->assertSame(['The Business plan allows 1 database server.'], $answer['databaseServers']);
        $this->assertSame($before, self::rows());
        Queue::assertNothingPushed();
    }

    public function test_fifty_variables_include_the_shared_variables_of_the_project(): void
    {
        $this->owner($this->acme);
        $shared = [];
        for ($i = 0; $i < 46; $i++) {
            $shared["SHARED_{$i}"] = 'x';
        }
        $project = Project::create(['customer_id' => $this->acme->id, 'name' => 'Shop', 'environment' => $shared]);
        $project->environments()->create(['name' => 'production']);
        $five = ['A' => '1', 'B' => '2', 'C' => '3', 'D' => '4', 'E' => '5'];

        $this->apply(self::blog($five))->assertStatus(422)
            ->assertJsonValidationErrors(['websites.blog.environment' => 'The website blog.example.com would have 51 environment variables with the variables of its project. A website can have 50. Remove some variables first.']);
        array_pop($five);
        $this->apply(self::blog($five))->assertStatus(202);
        $this->assertCount(50, Variables::forWebsite($this->member($this->acme, 'website', 'blog')));
    }

    /** @return array<string, string> */
    private static function variables(string $prefix, int $count): array
    {
        $variables = [];
        for ($i = 0; $i < $count; $i++) {
            $variables["{$prefix}_{$i}"] = 'x';
        }

        return $variables;
    }

    /** The website blog of a stack, with a Git source that gives its variables to the previews, and the preview of pull request 1. */
    private function blogWithPreview(Project $project, string $previewEnvironment, array $environment): array
    {
        $file = self::blog($environment);
        $file['websites']['blog']['git'] = ['repository' => 'https://github.com/example/blog.git', 'branch' => 'main'];
        $this->apply($file)->assertStatus(202);
        Website::query()->update(['status' => 'running']);
        $blog = $this->member($this->acme, 'website', 'blog');
        GitSource::where('website_id', $blog->id)->update(['preview_environment' => true]);
        $preview = $this->website($this->acme, $this->web, $this->php, 'pr-1.preview.example.com', [
            'project_environment_id' => $project->environments()->where('name', $previewEnvironment)->value('id'), 'environment' => $blog->fresh()->variables(), 'status' => 'running',
        ]);
        Preview::create(['website_id' => $blog->id, 'preview_website_id' => $preview->id, 'number' => 1, 'branch' => 'feature']);

        return [$file, $blog, $preview];
    }

    public function test_the_preview_checks_the_fifty_variables_of_the_previews_of_a_website(): void
    {
        $this->owner($this->acme);
        $project = Project::create(['customer_id' => $this->acme->id, 'name' => 'Shop']);
        $project->environments()->create(['name' => 'production']);
        $project->environments()->create(['name' => 'preview', 'environment' => self::variables('PREVIEW', 10)]);
        [$file, $blog, $preview] = $this->blogWithPreview($project, 'preview', self::variables('OWN', 30));

        // 41 variables fit in the website, but its preview gets them with the 10 variables of
        // the environment "preview".
        $file['websites']['blog']['environment'] = self::variables('OWN', 41);
        $message = 'The website pr-1.preview.example.com would have 51 environment variables with the variables of its project. A website can have 50. Remove some variables first.';
        $this->preview($file)->assertOk()->assertJsonPath('valid', false)->assertJsonPath('errors', ['websites.blog.environment' => [$message]]);
        $this->apply($file)->assertStatus(422)->assertJsonValidationErrors(['websites.blog.environment' => $message])->assertJsonMissingValidationErrors('environment');
        $this->assertCount(30, $blog->fresh()->variables());

        // 40 variables fit in the preview too. The preview gets them.
        $file['websites']['blog']['environment'] = self::variables('OWN', 40);
        $this->preview($file)->assertOk()->assertJsonPath('valid', true);
        $this->apply($file)->assertStatus(202);
        $this->assertCount(50, Variables::forWebsite($preview->fresh()));
    }

    public function test_the_previews_follow_a_website_that_goes_to_a_different_environment(): void
    {
        $this->owner($this->acme);
        $project = Project::create(['customer_id' => $this->acme->id, 'name' => 'Shop']);
        $production = $project->environments()->create(['name' => 'production']);
        $staging = $project->environments()->create(['name' => 'staging']);
        // No environment "preview": the previews are in the environment of their website.
        [$file, $blog, $preview] = $this->blogWithPreview($project, 'production', ['APP_ENV' => 'production']);
        $this->assertSame($production->id, $preview->project_environment_id);

        // The variables do not change: only the environment.
        $this->apply($file, ['environment' => 'staging'])->assertSuccessful();
        $this->assertSame($staging->id, $blog->fresh()->project_environment_id);
        $this->assertSame($staging->id, $preview->fresh()->project_environment_id);
    }

    public function test_a_failure_in_the_transaction_makes_nothing(): void
    {
        $this->owner($this->acme);
        $before = self::rows();
        DatabaseServer::created(function (DatabaseServer $server) {
            if ($server->name === 'shop-cache') {
                throw new RuntimeException('The database is full.');
            }
        });

        $this->apply(self::shop())->assertStatus(500);
        $this->assertSame($before, self::rows());
        Queue::assertNotPushed(SendJobToAgent::class);
    }

    public function test_the_jobs_reach_the_agents_after_the_commit(): void
    {
        $this->owner($this->acme);
        $jobs = $this->apply(self::shop())->assertStatus(202)->json('jobs');
        $this->assertCount(5, $jobs);
        foreach ($jobs as $job) {
            $row = AgentJob::findOrFail($job['id']);
            $this->assertNotNull($row->website_id ?? $row->database_server_id);
            Queue::assertPushed(SendJobToAgent::class, fn (SendJobToAgent $pushed) => $pushed->jobId === $row->id && $pushed->afterCommit === true);
        }
    }

    public function test_the_values_of_the_variables_are_only_in_the_websites(): void
    {
        $owner = $this->owner($this->acme);
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message.json_encode($message->context);
        });
        $answers = [$this->preview(self::shop())->assertOk()->getContent(), $this->apply(self::shop())->assertStatus(202)->getContent()];
        $project = $this->project($this->acme);
        $answers[] = $this->getJson("/api/v1/projects/{$project->id}/stack")->assertOk()->getContent();
        $answers[] = $this->getJson('/api/v1/projects')->assertOk()->getContent();
        $answers[] = $this->preview(self::shop())->assertOk()->getContent();

        $storefront = $this->member($this->acme, 'website', 'storefront');
        $this->assertSame('s3cret-Value-1', $storefront->variables()['DB_PASSWORD']);
        $this->assertStringNotContainsString('s3cret', (string) DB::table('websites')->where('id', $storefront->id)->value('environment'));
        $source = (string) DB::table('projects')->where('id', $project->id)->value('stack_source');
        $this->assertStringContainsString('"DB_PASSWORD":null', $source);
        $this->assertStringNotContainsString('s3cret', $source);
        $this->assertStringNotContainsString('c2hvcC1kZW1v', $source);
        $this->assertSame(self::shop()['websites']['storefront']['git'], $project->stack_source['websites']['storefront']['git']);
        foreach (DB::table('agent_jobs')->pluck('payload') as $payload) {
            $this->assertStringNotContainsString('s3cret', (string) $payload);
        }
        foreach (AuditEntry::all() as $entry) {
            $this->assertStringNotContainsString('s3cret', $entry->target.$entry->action);
        }
        foreach ($answers as $answer) {
            $this->assertStringNotContainsString('s3cret', $answer);
            $this->assertStringNotContainsString('c2hvcC1kZW1v', $answer);
        }
        foreach ($logged as $line) {
            $this->assertStringNotContainsString('s3cret', $line);
        }
        // The preview gives the names only.
        $this->assertSame(['set' => ['APP_ENV', 'APP_KEY', 'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'REDIS_HOST', 'REDIS_PORT', 'CATALOGUE_URL'], 'keep' => [], 'remove' => []],
            json_decode($answers[0], true)['members'][3]['environment']);
        $this->assertTrue(AuditEntry::where('user_id', $owner->id)->where('action', 'Applied stack')->exists());
    }

    public function test_values_keep_spaces_and_empty_strings(): void
    {
        $this->owner($this->acme);
        $this->apply(self::blog(['SPACED' => ' a ', 'EMPTY' => '']), ['project' => ' Blog '])->assertStatus(202)->assertJsonPath('project.name', 'Blog');
        $this->assertSame(['EMPTY' => '', 'SPACED' => ' a '], Website::where('name', 'blog.example.com')->firstOrFail()->variables());
    }

    public function test_references_resolve_to_members_of_the_same_stack(): void
    {
        $this->owner($this->acme);
        $file = self::shop();
        $file['websites']['storefront']['environment']['LITERAL'] = 'cost: $5, text: $${x} and $${shop-db.host}';
        // A command keeps ${HOME} for the shell of the container: only the values of the
        // variables have references.
        $file['websites']['queue']['command'] = 'echo ${HOME} && php artisan queue:work';
        $this->apply($file)->assertStatus(202);

        $storefront = $this->member($this->acme, 'website', 'storefront');
        $catalogue = $this->member($this->acme, 'website', 'catalogue');
        $variables = $storefront->variables();
        $this->assertSame('shop-db.internal', $variables['DB_HOST']);
        $this->assertSame('3306', $variables['DB_PORT']);
        $this->assertSame('shop-cache.internal', $variables['REDIS_HOST']);
        $this->assertSame('6379', $variables['REDIS_PORT']);
        $this->assertSame('http://'.Networks::hostOf($catalogue).':80/v1', $variables['CATALOGUE_URL']);
        $this->assertSame('http://'.$catalogue->name.':80/v1', $variables['CATALOGUE_URL']);
        $this->assertSame('cost: $5, text: ${x} and ${shop-db.host}', $variables['LITERAL']);
        $this->assertSame('mysql://catalogue:s3cret-Value-2@shop-db.internal:3306/catalogue', $catalogue->variables()['DATABASE_URL']);
        $this->assertSame('echo ${HOME} && php artisan queue:work', $this->member($this->acme, 'website', 'queue')->command);
    }

    public function test_a_reference_resolves_only_to_a_member_of_the_stack_in_the_same_network(): void
    {
        $this->owner($this->acme);
        // A database server that a person made, and a member of a different stack of the customer.
        $handMade = $this->databaseServerOf($this->website($this->acme, $this->web, $this->php, 'acme.example'), 'postgresql', ['name' => 'reports']);
        $this->apply(['databaseServers' => ['other-db' => ['engine' => 'mariadb']]], ['project' => 'Other'])->assertStatus(202);
        $refs = function (string $value): array {
            $file = self::shop();
            $file['websites']['storefront']['environment']['TARGET'] = $value;

            return $file;
        };
        $before = self::rows();

        $this->apply($refs('${reports.host}'))->assertJsonValidationErrors(['websites.storefront.environment.TARGET' => 'The value refers to the member reports. The stack has no website or database server with this name.']);
        $this->apply($refs('${other-db.port}'))->assertJsonValidationErrors(['websites.storefront.environment.TARGET' => 'The value refers to the member other-db. The stack has no website or database server with this name.']);
        $this->apply($refs('${queue.host}'))->assertJsonValidationErrors(['websites.storefront.environment.TARGET' => 'The member queue is a worker. A worker serves no HTTP, so no member can connect to it.']);
        $this->apply($refs('${HOME}'))->assertJsonValidationErrors(['websites.storefront.environment.TARGET' => 'Write $${ for the text ${. A reference has the form ${member.host} or ${member.port}.']);
        $this->apply($refs('${shop-db.password}'))->assertJsonValidationErrors(['websites.storefront.environment.TARGET' => 'Use host or port after the name of the member, for example ${shop-db.host}.']);
        $this->assertSame($before, self::rows());
        $this->assertSame(0, StackMember::where('database_server_id', $handMade->id)->count());

        // With no network in the file, the members share the network "default". A member that
        // left "default" by hand shares no network with the others.
        $file = self::shop();
        unset($file['network']);
        $this->apply($file)->assertStatus(202);
        $db = $this->member($this->acme, 'databaseServer', 'shop-db');
        NetworkMember::where('database_server_id', $db->id)->delete();
        $this->apply($file)->assertStatus(422)->assertJsonValidationErrors(['websites.storefront.environment.DB_HOST' => 'The website storefront and the member shop-db are in no network together. Add network to the stack file.']);
    }

    public function test_a_second_apply_changes_and_adds_members_by_name(): void
    {
        $this->owner($this->acme);
        $this->apply(self::shop())->assertStatus(202);
        $storefront = $this->member($this->acme, 'website', 'storefront');
        $storefront->update(['status' => 'running']);
        $file = self::shop();
        $file['websites']['storefront']['environment']['APP_ENV'] = 'staging';
        $file['websites']['admin'] = ['kind' => 'private', 'runtime' => ['family' => 'node', 'version' => '24'], 'environment' => ['API' => 'http://${catalogue.host}']];

        $answer = $this->apply($file)->assertStatus(202)->json();
        $rows = collect($answer['plan']['members'])->keyBy('name');
        $this->assertSame('change', $rows['storefront']['action']);
        $this->assertSame([['field' => 'environment', 'from' => null, 'to' => null]], $rows['storefront']['changes']);
        $this->assertTrue($rows['storefront']['restart']);
        $this->assertSame(['unchanged', 'unchanged', 'unchanged', 'unchanged', 'add'], [$rows['shop-db']['action'], $rows['shop-cache']['action'], $rows['catalogue']['action'], $rows['queue']['action'], $rows['admin']['action']]);
        // The new website joins the network of the stack.
        $this->assertSame('change', $rows['shop']['action']);
        $this->assertSame(['CreateWebsite', 'SetRuntime'], array_column($answer['jobs'], 'action'));
        $this->assertSame($storefront->id, $answer['jobs'][1]['websiteId']);
        $this->assertSame('Apply stack', $answer['jobs'][1]['title']);
        $this->assertSame('staging', $storefront->fresh()->variables()['APP_ENV']);
        $this->assertSame(7, StackMember::count());
        $this->assertSame(1, Project::count());
        $admin = $this->member($this->acme, 'website', 'admin');
        $this->assertSame('http://'.$this->member($this->acme, 'website', 'catalogue')->name, $admin->variables()['API']);
    }

    public function test_null_keeps_a_value_and_the_names_of_the_previous_file_go(): void
    {
        $this->owner($this->acme);
        $this->apply(self::shop())->assertStatus(202);
        $project = $this->project($this->acme);
        $storefront = $this->member($this->acme, 'website', 'storefront');
        // A person sets a variable by hand. No file had it.
        $storefront->update(['status' => 'running', 'environment' => $storefront->variables() + ['MANUAL' => 'by-hand']]);

        // The stored file applied again changes nothing.
        $stored = $this->getJson("/api/v1/projects/{$project->id}/stack")->assertOk()->json('file');
        $this->assertNull($stored['websites']['storefront']['environment']['DB_PASSWORD']);
        $answer = $this->apply($stored)->assertOk()->assertJsonPath('jobs', [])->json('plan');
        $this->assertSame(['add' => 0, 'change' => 0, 'unchanged' => 6, 'retry' => 0, 'remove' => 0, 'keep' => 0], $answer['counts']);
        $this->assertSame('s3cret-Value-1', $storefront->fresh()->variables()['DB_PASSWORD']);

        // A name of the previous file that the new file does not have goes. The name that the
        // person set stays.
        unset($stored['websites']['storefront']['environment']['APP_ENV']);
        $answer = $this->apply($stored)->assertStatus(202)->json();
        $this->assertSame(['APP_ENV'], $answer['plan']['members'][3]['environment']['remove']);
        $variables = $storefront->fresh()->variables();
        $this->assertArrayNotHasKey('APP_ENV', $variables);
        $this->assertSame('by-hand', $variables['MANUAL']);
        $this->assertSame('s3cret-Value-1', $variables['DB_PASSWORD']);

        // null for a name that the website does not have.
        $stored['websites']['storefront']['environment']['NEW_NAME'] = null;
        $this->apply($stored)->assertJsonValidationErrors(['websites.storefront.environment.NEW_NAME' => 'Give a value. The website has no value for this variable.']);
        $this->preview(['websites' => ['blog' => ['kind' => 'public', 'domain' => 'blog.example.com', 'runtime' => ['family' => 'frankenphp', 'version' => '8.4'], 'environment' => ['X' => null]]]])
            ->assertOk()->assertJsonPath('errors', fn (array $errors) => $errors['websites.blog.environment.X'] === ['Give a value. The website has no value for this variable.']);
    }

    // While the storage of a website is on, the storage sets the names of the storage variables
    // (docs/storage.md#the-variables).
    public function test_a_file_cannot_set_a_storage_variable_while_the_storage_is_on(): void
    {
        $this->owner($this->acme);
        $this->apply(self::shop())->assertStatus(202);
        $storefront = $this->member($this->acme, 'website', 'storefront');
        $before = $storefront->variables();
        $instance = StorageInstance::forceCreate(['customer_id' => $this->acme->id, 'server_id' => $this->web->id, 'port' => 18000, 'limits' => [],
            'panel_access_key' => 'CF0123456789ABCDEFGH', 'panel_secret_key' => 'secret']);
        StorageBucket::forceCreate(['customer_id' => $this->acme->id, 'storage_instance_id' => $instance->id, 'name' => 'storefront-files', 'website_id' => $storefront->id]);

        $stack = self::shop();
        $stack['websites']['storefront']['environment']['AWS_BUCKET'] = 'mine';
        $this->apply($stack)->assertJsonValidationErrors(['websites.storefront.environment.AWS_BUCKET' => 'The storage of the website sets AWS_BUCKET.']);
        $this->assertSame($before, $storefront->fresh()->variables());
    }

    public function test_a_plan_of_a_reseller_is_only_for_the_customers_of_the_reseller(): void
    {
        $reseller = $this->customer($this->business, ['name' => 'Hosting Reseller Ltd', 'email' => 'it@reseller.example']);
        $this->plan(['name' => 'Reseller Gold', 'reseller_id' => $reseller->id]);
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        $file = self::blog();
        $file['websites']['blog']['plan'] = 'Reseller Gold';
        $message = 'Hosting Reseller Ltd made the Reseller Gold plan. Only the customers of Hosting Reseller Ltd can have it.';
        $this->preview($file, ['customerId' => $this->acme->id])->assertOk()->assertJsonPath('valid', false)->assertJsonPath('errors', ['websites.blog.plan' => [$message]]);
        $this->apply($file, ['customerId' => $this->acme->id])->assertStatus(422)->assertJsonValidationErrors(['websites.blog.plan' => $message]);
        $this->assertSame(0, Website::count());
    }

    public function test_a_reseller_selects_a_plan_that_it_made_and_a_reseller_further_up_cannot(): void
    {
        $top = $this->customer($this->business, ['name' => 'Top Hosting', 'email' => 'ops@top.example', 'role' => 'reseller']);
        $middle = $this->customer($this->business, ['name' => 'Middle Web', 'email' => 'ops@middle.example', 'role' => 'reseller', 'reseller_id' => $top->id]);
        $this->acme->update(['reseller_id' => $middle->id]);
        $this->plan(['name' => 'Middle Gold', 'reseller_id' => $middle->id]);
        $this->plan(['name' => 'Top Silver', 'reseller_id' => $top->id]);
        $file = self::blog();

        // Middle made the plan, so Middle can give it to its customer.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Reseller, $middle));
        $file['websites']['blog']['plan'] = 'Middle Gold';
        $this->preview($file, ['customerId' => $this->acme->id])->assertOk()->assertJsonPath('valid', true);

        // Only the direct reseller selects a plan for a customer.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Reseller, $top));
        $file['websites']['blog']['plan'] = 'Top Silver';
        $message = 'Only an administrator or Middle Web can select the plan of a website of '.$this->acme->name.'.';
        $this->preview($file, ['customerId' => $this->acme->id])->assertOk()->assertJsonPath('valid', false)->assertJsonPath('errors', ['websites.blog.plan' => [$message]]);
        $this->apply($file, ['customerId' => $this->acme->id])->assertStatus(422)->assertJsonValidationErrors(['websites.blog.plan' => $message]);
        $this->assertSame(0, Website::count());
    }

    public function test_a_website_that_deploys_with_a_github_account_keeps_the_account(): void
    {
        $this->owner($this->acme);
        $this->fakeGitHub();
        $this->apply(self::blog())->assertStatus(202);
        Website::query()->update(['status' => 'running']);
        $blog = $this->member($this->acme, 'website', 'blog');
        $installation = $this->githubInstallation($this->githubApp(), $this->acme);
        $this->githubSource($blog, $installation);

        // The repository and the branch of the source: the website keeps the account, and the
        // panel does not ask GitHub.
        $file = self::blog();
        $file['websites']['blog']['git'] = ['repository' => 'https://github.com/acme-example/api.git', 'branch' => 'main', 'trigger' => 'webhook'];
        $this->preview($file)->assertOk()->assertJsonPath('valid', true);
        $this->apply($file)->assertOk();
        $source = $blog->fresh()->gitSource;
        $this->assertSame([$installation->id, 'acme-example/api', 'webhook'], [$source->github_installation_id, $source->github_repository, $source->trigger]);
        $this->assertSame(0, $this->tokenRequests());

        // A repository of a different GitHub account: the error is at the field of the repository.
        $file['websites']['blog']['git']['repository'] = 'https://github.com/other-example/api.git';
        $this->preview($file)->assertOk()->assertJsonPath('valid', false)
            ->assertJsonPath('errors', ['websites.blog.git.repository' => ['The repository must belong to the GitHub account acme-example.']]);
        $this->assertSame($installation->id, $source->fresh()->github_installation_id);
    }

    public function test_the_plan_the_git_settings_the_network_and_the_environment_change(): void
    {
        $agency = $this->plan(['name' => 'Agency', 'websites' => 50, 'limits' => ['vcpus' => 4, 'memoryBytes' => 4 * 1024 ** 3, 'diskBytes' => 50 * 1024 ** 3, 'diskIoBytesPerSecond' => 100 * 1024 ** 2, 'processes' => 200]]);
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user());
        $body = ['customerId' => $this->acme->id];
        $this->apply(self::shop(), $body)->assertStatus(202);
        Website::query()->update(['status' => 'running']);
        DatabaseServer::query()->update(['status' => DatabaseServer::RUNNING]);
        $project = $this->project($this->acme);
        $staging = $project->environments()->create(['name' => 'staging', 'environment' => ['APP_DEBUG' => 'true']]);
        $storefront = $this->member($this->acme, 'website', 'storefront');
        $old = $this->member($this->acme, 'network', 'shop');

        $file = self::shop();
        $file['network'] = 'backend';
        $file['websites']['storefront']['plan'] = 'Agency';
        $file['websites']['storefront']['git']['branch'] = 'release';
        $answer = $this->apply($file, $body + ['environment' => 'staging'])->assertStatus(202)->json();

        $rows = collect($answer['plan']['members'])->keyBy(fn (array $m) => $m['type'].':'.$m['name']);
        $this->assertSame(['add', 'keep'], [$rows['network:backend']['action'], $rows['network:shop']['action']]);
        $changes = collect($rows['website:storefront']['changes'])->keyBy('field');
        $this->assertSame(['from' => 'main', 'to' => 'release'], array_slice($changes['git.branch'], 1));
        $this->assertSame(['from' => 'Business', 'to' => 'Agency'], array_slice($changes['plan'], 1));
        $this->assertSame(['from' => 'production', 'to' => 'staging'], array_slice($changes['projectEnvironment'], 1));
        $this->assertSame(['from' => 'shop', 'to' => 'backend'], array_slice($changes['network'], 1));
        $this->assertSame('The file changes the deploy settings, the plan, the environment of the project and the network of this website.', $rows['website:storefront']['reason']);
        // The plan jobs, and a new container with the variables of "staging". No deploy.
        $this->assertSame($agency->id, $storefront->fresh()->plan_id);
        $this->assertContains('SetLimits', array_column(array_filter($answer['jobs'], fn ($j) => $j['websiteId'] === $storefront->id), 'action'));
        $this->assertSame('release', GitSource::where('website_id', $storefront->id)->value('branch'));
        $this->assertFalse(AgentJob::where('action', AgentAction::Deploy->value)->exists());
        $this->assertSame('true', Variables::forWebsite($storefront->fresh())['APP_DEBUG']);
        $this->assertSame($staging->id, $this->member($this->acme, 'databaseServer', 'shop-db')->project_environment_id);
        // The members join the new network and leave the old one, which stays (no prune).
        $backend = $this->member($this->acme, 'network', 'backend');
        $this->assertSame(3, NetworkMember::where('network_id', $backend->id)->whereNotNull('website_id')->count());
        $this->assertSame(2, NetworkMember::where('network_id', $backend->id)->whereNotNull('database_server_id')->count());
        $this->assertSame(0, NetworkMember::where('network_id', $old->id)->count());
        $this->assertNotNull($old->fresh());
        // The environment of the next apply is the environment of the members.
        $this->preview(self::shop(), $body)->assertOk()->assertJsonPath('environment.name', 'staging');
    }

    public function test_kind_domain_runtime_image_engine_and_version_cannot_change(): void
    {
        $this->owner($this->acme);
        $this->apply(self::shop())->assertStatus(202);
        $file = self::shop();
        $file['websites']['catalogue']['kind'] = 'worker';
        $file['websites']['storefront']['domain'] = 'www.example.com';
        $file['websites']['storefront']['runtime'] = ['family' => 'node', 'version' => '24'];
        unset($file['websites']['storefront']['documentRoot']);
        $this->customerImage($this->acme, 'other-worker');
        $file['websites']['queue']['image'] = 'other-worker';
        $file['databaseServers']['shop-db']['engine'] = 'postgresql';
        $file['databaseServers']['shop-cache']['version'] = '8';

        $errors = $this->apply($file)->assertStatus(422)->json('errors');
        $this->assertSame(['websites.catalogue.kind', 'websites.storefront.domain', 'websites.storefront.runtime', 'websites.queue.image', 'databaseServers.shop-db.engine', 'databaseServers.shop-cache.version'],
            array_values(array_intersect(['websites.catalogue.kind', 'websites.storefront.domain', 'websites.storefront.runtime', 'websites.queue.image', 'databaseServers.shop-db.engine', 'databaseServers.shop-cache.version'], array_keys($errors))));
        $this->assertSame(['The engine of a database server cannot change. Give the member a different name. An apply with prune then removes the old database server.'], $errors['databaseServers.shop-db.engine']);
    }

    public function test_prune_removes_only_members_that_the_stack_made(): void
    {
        $this->owner($this->acme);
        $this->apply(self::shop())->assertStatus(202);
        Website::query()->update(['status' => 'running']);
        DatabaseServer::query()->update(['status' => DatabaseServer::RUNNING]);
        $project = $this->project($this->acme);
        $environment = $project->environments()->first();
        // A website that a person made in the same project and environment.
        $handMade = $this->website($this->acme, $this->web, $this->php, 'api.example.com', ['project_environment_id' => $environment->id]);
        $file = self::shop();
        unset($file['network'], $file['websites']['catalogue'], $file['databaseServers']['shop-cache']);
        unset($file['websites']['storefront']['environment']['CATALOGUE_URL'], $file['websites']['storefront']['environment']['REDIS_HOST'], $file['websites']['storefront']['environment']['REDIS_PORT']);
        unset($file['websites']['queue']['environment']['REDIS_HOST'], $file['websites']['queue']['environment']['REDIS_PORT']);

        // Without prune, the panel keeps each member.
        $rows = collect($this->apply($file)->assertSuccessful()->json('plan.members'))->keyBy('name');
        $this->assertSame(['keep', 'keep', 'keep'], [$rows['catalogue']['action'], $rows['shop-cache']['action'], $rows['shop']['action']]);
        $this->assertNotNull($this->member($this->acme, 'website', 'catalogue'));

        // A job that makes the database server is not complete: the apply waits.
        $this->preview($file, ['prune' => true])->assertOk()
            ->assertJsonPath('errors', fn (array $errors) => $errors['databaseServers.shop-cache'] === ['A change of the database server shop-cache is in progress. Try again when it is complete.']);
        AgentJob::query()->update(['state' => JobState::Succeeded->value]);

        // A person adds the hand-made website to the network of the stack. The removal of the
        // network would take it out, so prune refuses it.
        $network = $this->member($this->acme, 'network', 'shop');
        $this->patchJson("/api/v1/networks/{$network->id}", ['websiteIds' => [$handMade->id]])->assertOk();
        $message = 'The network shop has members that the stack did not make: api.example.com. Remove them from the network first, or apply without prune.';
        $this->preview($file, ['prune' => true])->assertOk()->assertJsonPath('errors', ['network' => [$message]]);
        $this->apply($file, ['prune' => true])->assertStatus(422)->assertJsonValidationErrors(['network' => $message]);
        $this->assertNotNull($network->fresh());
        $this->assertNotNull($this->member($this->acme, 'website', 'catalogue'));
        $this->patchJson("/api/v1/networks/{$network->id}", ['websiteIds' => []])->assertOk();

        // With prune, it removes the members of the stack only.
        $catalogue = $this->member($this->acme, 'website', 'catalogue');
        $cache = $this->member($this->acme, 'databaseServer', 'shop-cache');
        $answer = $this->apply($file, ['prune' => true])->assertStatus(202)->json();
        $rows = collect($answer['plan']['members'])->keyBy('name');
        $this->assertSame(['remove', 'remove', 'remove'], [$rows['catalogue']['action'], $rows['shop-cache']['action'], $rows['shop']['action']]);
        $this->assertSame('The file has no member catalogue. prune is true, so the apply removes it.', $rows['catalogue']['reason']);
        $this->assertTrue(AgentJob::where(['website_id' => $catalogue->id, 'action' => AgentAction::DeleteWebsite->value])->exists());
        $this->assertTrue(AgentJob::where(['database_server_id' => $cache->id, 'action' => AgentAction::DeleteDatabaseServer->value])->exists());
        $this->assertNull($network->fresh());
        $this->assertNotNull($handMade->fresh());
        $this->assertFalse(AgentJob::where('website_id', $handMade->id)->exists());
        $this->assertArrayNotHasKey('api', $rows->all());
        $this->assertTrue(AuditEntry::where(['action' => 'Removed network', 'target' => 'shop'])->exists());

        // A database server with databases stays.
        $db = $this->member($this->acme, 'databaseServer', 'shop-db');
        $db->databases()->create(['engine' => 'mariadb', 'name' => 'shop_main', 'website_id' => $handMade->id]);
        unset($file['databaseServers']);
        $file['websites']['storefront']['environment'] = ['APP_ENV' => 'production'];
        $file['websites']['queue']['environment'] = [];
        $this->apply($file, ['prune' => true])->assertStatus(422)
            ->assertJsonValidationErrors(['databaseServers.shop-db' => 'The database server shop-db has 1 database. Remove the databases first, or keep the member in the file.']);
        $this->assertSame(DatabaseServer::RUNNING, $db->fresh()->status);
    }

    public function test_a_network_that_a_person_renamed_stays_a_member_of_the_stack(): void
    {
        $this->owner($this->acme);
        $this->apply(self::shop())->assertStatus(202);
        Website::query()->update(['status' => 'running']);
        DatabaseServer::query()->update(['status' => DatabaseServer::RUNNING]);
        $old = $this->member($this->acme, 'network', 'shop');
        $this->patchJson("/api/v1/networks/{$old->id}", ['name' => 'shop-old'])->assertOk();
        $key = fn (array $m) => $m['type'].':'.$m['name'];

        // The file names "shop" again: the apply makes a new network "shop". The members leave
        // the renamed network, which the stack keeps (no prune).
        $rows = collect($this->preview(self::shop())->assertOk()->assertJsonPath('valid', true)->json('members'))->keyBy($key);
        $this->assertSame(['add', 'keep'], [$rows['network:shop']['action'], $rows['network:shop-old']['action']]);
        $this->assertSame(['field' => 'network', 'from' => 'shop-old', 'to' => 'shop'], collect($rows['website:storefront']['changes'])->firstWhere('field', 'network'));
        $this->apply(self::shop())->assertSuccessful();
        $new = Network::where(['customer_id' => $this->acme->id, 'name' => 'shop'])->firstOrFail();
        $this->assertSame(5, NetworkMember::where('network_id', $new->id)->count());
        $this->assertSame(0, NetworkMember::where('network_id', $old->id)->count());
        $this->assertSame(['shop' => $new->id, 'shop-old' => $old->id], StackMember::where('type', StackMember::NETWORK)->orderBy('name')->pluck('network_id', 'name')->all());

        // With prune, the apply removes the renamed network.
        $rows = collect($this->apply(self::shop(), ['prune' => true])->assertSuccessful()->json('plan.members'))->keyBy($key);
        $this->assertSame(['unchanged', 'remove'], [$rows['network:shop']['action'], $rows['network:shop-old']['action']]);
        $this->assertNull($old->fresh());
        $this->assertNotNull($new->fresh());
    }

    public function test_prune_keeps_a_website_while_the_panel_copies_it(): void
    {
        $this->owner($this->acme);
        $this->apply(self::blog())->assertStatus(202);
        $blog = $this->member($this->acme, 'website', 'blog');
        // The job that makes a clone of the website reads its files and its databases.
        $clone = $this->website($this->acme, $this->web, $this->php, 'shop.example', ['cloned_from' => $blog->id, 'copy_pending' => true, 'status' => 'starting']);
        AgentJob::create(['server_id' => $this->web->id, 'website_id' => $clone->id, 'customer_id' => $this->acme->id, 'action' => AgentAction::CreateWebsite, 'title' => 'Clone',
            'payload' => [], 'steps' => AgentAction::CreateWebsite->steps(), 'step' => 0, 'state' => JobState::Running]);

        $file = ['websites' => ['news' => ['kind' => 'public', 'domain' => 'news.example.com', 'runtime' => ['family' => 'frankenphp', 'version' => '8.4']]]];
        $this->apply($file, ['prune' => true])->assertStatus(422)
            ->assertJsonValidationErrors(['websites.blog' => 'The panel makes a staging copy or a clone of the website blog.example.com now. Try again when it is complete.']);
        $this->assertNotNull($blog->fresh());
    }

    public function test_a_failed_member_is_made_again_and_a_member_removed_by_hand_is_added_again(): void
    {
        $this->owner($this->acme);
        $this->apply(self::shop())->assertStatus(202);
        Website::query()->update(['status' => 'running']);
        DatabaseServer::query()->update(['status' => DatabaseServer::RUNNING]);
        $storefront = $this->member($this->acme, 'website', 'storefront');
        $cache = $this->member($this->acme, 'databaseServer', 'shop-cache');
        $storefront->update(['status' => 'failed']);
        $cache->update(['status' => DatabaseServer::FAILED]);
        // A person removes the worker by hand: the link goes with it.
        $queue = $this->member($this->acme, 'website', 'queue');
        $queue->delete();
        $this->assertSame(5, StackMember::count());

        $answer = $this->apply(self::shop())->assertStatus(202)->json();
        $rows = collect($answer['plan']['members'])->keyBy('name');
        $this->assertSame(['retry', 'retry', 'add'], [$rows['storefront']['action'], $rows['shop-cache']['action'], $rows['queue']['action']]);
        $this->assertSame(['CreateWebsite', 'SetDatabaseServer', 'CreateWebsite'], array_column($answer['jobs'], 'action'));
        $this->assertSame('starting', $storefront->fresh()->status->value);
        $this->assertSame(DatabaseServer::STARTING, $cache->fresh()->status);
        $this->assertNotSame($queue->id, $this->member($this->acme, 'website', 'queue')->id);
        $this->assertSame(6, StackMember::count());
    }

    public function test_the_preview_lists_each_member_and_makes_nothing(): void
    {
        $this->owner($this->acme);
        $answer = $this->preview(self::shop())->assertOk()->assertJsonPath('valid', true)->assertJsonPath('errors', [])->json();
        $this->assertSame(['add', 'add', 'add', 'add', 'add', 'add'], array_column($answer['members'], 'action'));
        $this->assertSame('The stack has no member shop-db. The apply makes a MariaDB database server.', $answer['members'][1]['reason']);
        $this->assertSame('The stack has no member catalogue. The apply makes a private website.', $answer['members'][4]['reason']);
        $this->assertSame(['id' => null, 'name' => 'Shop', 'action' => 'add'], $answer['project']);
        $this->assertSame(0, Project::count());
        $this->assertSame(0, AgentJob::count());
        $this->assertSame(0, AuditEntry::count());

        $this->apply(self::shop())->assertStatus(202);
        Website::query()->update(['status' => 'running']);
        $this->member($this->acme, 'databaseServer', 'shop-cache')->update(['status' => DatabaseServer::FAILED]);
        $before = self::rows();
        $file = self::shop();
        unset($file['websites']['queue']);
        $file['websites']['storefront']['environment']['APP_ENV'] = 'staging';
        $answer = $this->preview($file, ['prune' => true])->assertOk()->json();
        $rows = collect($answer['members'])->keyBy('name');
        $this->assertSame(['unchanged', 'unchanged', 'retry', 'change', 'unchanged', 'remove'],
            [$rows['shop']['action'], $rows['shop-db']['action'], $rows['shop-cache']['action'], $rows['storefront']['action'], $rows['catalogue']['action'], $rows['queue']['action']]);
        $this->assertSame(['add' => 0, 'change' => 1, 'unchanged' => 3, 'retry' => 1, 'remove' => 1, 'keep' => 0], $answer['counts']);
        $this->assertSame('running', $rows['storefront']['resource']['status']);
        $this->assertSame($before, self::rows());

        // A suspended customer: the preview shows the error, and the apply refuses.
        $this->acme->forceFill(['suspended' => true])->save();
        $this->preview($file)->assertOk()->assertJsonPath('valid', false)->assertJsonPath('errors.customerId', ['This customer is suspended. Lift the suspension first.']);
        $this->apply($file)->assertStatus(409);
        $this->assertSame($before, self::rows());
    }

    public function test_the_stack_route_shows_the_stored_file_and_the_state_of_each_member(): void
    {
        $this->owner($this->acme);
        $this->apply(self::shop())->assertStatus(202);
        $project = $this->project($this->acme);
        $this->member($this->acme, 'databaseServer', 'shop-db')->update(['status' => DatabaseServer::FAILED]);

        $answer = $this->getJson("/api/v1/projects/{$project->id}/stack")->assertOk()
            ->assertJsonPath('projectId', $project->id)->assertJsonPath('environment', 'production')
            ->assertJsonPath('file.network', 'shop')->assertJsonPath('file.websites.queue.environment.DB_PASSWORD', null)->json();
        $this->assertNotNull($answer['appliedAt']);
        $members = collect($answer['members'])->keyBy('name');
        $this->assertSame(['network', 'shop', null, null], [$members['shop']['type'], $members['shop']['resourceName'], $members['shop']['status'], $members['shop']['job']]);
        $this->assertSame(['failed', 'Create database server shop-db', 'queued'], [$members['shop-db']['status'], $members['shop-db']['job']['title'], $members['shop-db']['job']['state']]);
        $this->assertSame(['shop.example.com', 'starting'], [$members['storefront']['resourceName'], $members['storefront']['status']]);
        $this->getJson('/api/v1/projects')->assertOk()->assertJsonPath('data.0.stack.members', 6);

        // A project that no stack made, and a project of a different customer.
        $other = Project::create(['customer_id' => $this->acme->id, 'name' => 'Blog']);
        $this->getJson("/api/v1/projects/{$other->id}/stack")->assertOk()->assertJsonPath('file', null)->assertJsonPath('members', [])->assertJsonPath('appliedAt', null);
        $theirs = Project::create(['customer_id' => $this->bravo->id, 'name' => 'Theirs']);
        $this->getJson("/api/v1/projects/{$theirs->id}/stack")->assertNotFound();
    }
}
