<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\WebsiteStatus;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Database;
use App\Models\Image;
use App\Models\Pack;
use App\Models\Server;
use App\Models\Setting;
use App\Models\Website;
use App\Models\WebsiteApp;
use App\Services\Apps\Apps;
use App\Services\JobOutcome;
use App\Services\Packs\PackManifest;
use App\Services\Packs\Packs;
use App\Services\WebsiteEdge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The install of an app from an app pack (docs/packs.md#the-app-contract-cf-app1): the
 * catalogue, the checks of a new website with an app, and the chain of jobs that installs it.
 */
class AppInstallTest extends TestCase
{
    private Customer $customer;

    private Server $web;

    private Image $php84;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = $this->customer($this->plan(['features' => ['apps' => 5]]));
        $this->web = $this->server(['name' => 'web-1', 'agent_features' => [Apps::FEATURE], 'agent_packs' => [['slug' => 'joomla', 'version' => '1.0.0'], ['slug' => 'notes', 'version' => '1.0.0']]]);
        $this->php84 = $this->image();
    }

    /** An app pack like the Joomla pack of the demonstration, with changes. A null value removes the key. */
    private function manifest(array $app = [], array $top = []): string
    {
        return json_encode(array_merge([
            'contract' => PackManifest::CONTRACT_3, 'kind' => PackManifest::KIND_APP, 'slug' => 'joomla', 'name' => 'Joomla', 'version' => '1.0.0',
            'publisher' => 'Cloudfactory', 'description' => 'Joomla, a content management system.',
            'app' => array_filter(array_merge([
                'contract' => 'cf-app/1', 'version' => '6.2.1',
                'runtimes' => [['runtime' => 'frankenphp', 'versions' => ['8.5', '8.4']], ['runtime' => 'apache-php-fpm', 'versions' => ['8.5', '8.4']]],
                'databases' => [
                    ['engine' => 'mariadb', 'environment' => ['DB_URL' => 'mysql://{database.user}:{database.password}@{database.host}:{database.port}/{database.name}']],
                    ['engine' => 'postgresql'],
                ],
                'fields' => ['title', 'adminUser', 'adminEmail'],
                'secrets' => ['jwt'],
                'minMemory' => '256', 'minDisk' => '1024', 'documentRoot' => 'public',
                'phpExtensions' => ['intl', 'gd', 'zip'],
                'archives' => [['url' => 'https://example.com/joomla.tar.gz', 'sha256' => str_repeat('ab', 32)]],
                'environment' => ['APP_URL' => '{url}', 'APP_SECRET' => '{secret}', 'JWT_SECRET' => '{secret.jwt}', 'DB_ENGINE' => '{database.engine}', 'LOG' => '{"level":"info"}'],
                'setup' => ['php installation/joomla.php install --site-name="$CF_APP_TITLE"'],
                'cron' => [['schedule' => '*/15 * * * *', 'command' => 'php cli/joomla.php scheduler:run']],
                'adminPath' => '/administrator/',
            ], $app), fn ($value) => $value !== null),
        ], $top), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    }

    private function pack(array $app = [], array $top = []): Pack
    {
        $manifest = $this->manifest($app, $top);
        $spec = PackManifest::parse($manifest);

        return Pack::create([
            'slug' => $spec['slug'], 'kind' => $spec['kind'], 'name' => $spec['name'], 'version' => $spec['version'], 'publisher' => $spec['publisher'],
            'description' => $spec['description'], 'manifest' => $manifest,
        ]);
    }

    /** A Node.js app with SQLite: no fields with an administrator and no database. */
    private function nodePack(): Pack
    {
        return $this->pack([
            'version' => '2.0.0', 'runtimes' => [['runtime' => 'node', 'versions' => ['24']]], 'databases' => [['engine' => 'none']],
            'fields' => ['locale', 'timezone'], 'secrets' => [], 'documentRoot' => null, 'phpExtensions' => null, 'minMemory' => null, 'minDisk' => null,
            'environment' => ['TZ' => '{timezone}', 'LANG' => '{locale}', 'DATA' => 'sqlite:data/app.db'], 'build' => ['npm ci --omit=dev'], 'start' => 'exec node server.js',
            'setup' => [], 'cron' => [], 'adminPath' => '/',
        ], ['slug' => 'notes', 'name' => 'Notes']);
    }

    private function nodeImage(): Image
    {
        return $this->image(['name' => 'Node.js 24', 'family' => 'node', 'php_version' => null, 'runtime_version' => '24', 'reference' => 'ghcr.io/cloudfactory/node24']);
    }

    private function finish(AgentJob $job, JobState $state, array $result = [], ?string $error = null): void
    {
        app(JobOutcome::class)->started($job);
        app(JobOutcome::class)->finish($job, $state, $error, $result);
    }

    private function lastJob(AgentAction $action): AgentJob
    {
        return AgentJob::where('action', $action)->latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function input(array $app = [], array $more = []): array
    {
        return ['name' => 'news.example', 'imageId' => $this->php84->id, ...$more,
            'app' => ['pack' => 'joomla', 'engine' => 'mariadb', 'title' => 'Acme news', 'adminUser' => 'olu', 'adminEmail' => 'Olu@News.example', ...$app]];
    }

    public function test_the_catalogue_has_the_versions_and_the_engines_of_the_panel(): void
    {
        $this->pack();
        $this->nodePack();
        $php85 = $this->image(['name' => 'FrankenPHP · PHP 8.5', 'php_version' => '8.5', 'reference' => 'ghcr.io/cloudfactory/frankenphp-php8.5']);
        // An image that an administrator added is not for an app.
        $this->image(['name' => 'Custom', 'family' => 'frankenphp', 'php_version' => '8.4', 'custom' => true, 'reference' => 'registry.example/custom']);
        $other = $this->customer(null, ['name' => 'Other Ltd', 'email' => 'it@other.example']);
        $this->actingWith($this->user(Role::Owner, $this->customer));
        $website = $this->website($this->customer, $this->web, $this->php84, 'shop.example');
        WebsiteApp::create(['website_id' => $website->id, 'slug' => 'joomla', 'name' => 'Joomla', 'pack_version' => '1.0.0', 'app_version' => '6.2.1', 'manifest_sha256' => str_repeat('0', 64),
            'runtime' => 'frankenphp', 'engine' => 'mariadb', 'status' => WebsiteApp::READY, 'cron' => [], 'backup' => [], 'restore' => [], 'secrets' => ['secret' => '', 'named' => []]]);

        $this->getJson('/api/v1/apps')->assertOk()
            ->assertJsonPath('meta', ['appsLimit' => 5, 'appsUsed' => 1])
            ->assertJsonPath('data.0.slug', 'joomla')
            ->assertJsonPath('data.0.version', '6.2.1')
            ->assertJsonPath('data.0.packVersion', '1.0.0')
            ->assertJsonPath('data.0.fields', ['title', 'adminUser', 'adminEmail'])
            ->assertJsonPath('data.0.minMemory', '256')
            ->assertJsonPath('data.0.adminPath', '/administrator/')
            // Apache + PHP-FPM has no image in the panel.
            ->assertJsonPath('data.0.runtimes', [['runtime' => 'frankenphp', 'label' => 'FrankenPHP', 'versions' => [
                ['version' => '8.5', 'imageId' => $php85->id], ['version' => '8.4', 'imageId' => $this->php84->id],
            ]]])
            ->assertJsonPath('data.0.databases', [['engine' => 'mariadb', 'name' => 'MariaDB'], ['engine' => 'postgresql', 'name' => 'PostgreSQL']])
            ->assertJsonPath('data.0.available', true)
            // The panel has no image of Node.js 24.
            ->assertJsonPath('data.1.slug', 'notes')
            ->assertJsonPath('data.1.runtimes', [])
            ->assertJsonPath('data.1.databases', [['engine' => 'none', 'name' => 'No database']])
            ->assertJsonPath('data.1.available', false);
        $this->getJson("/api/v1/apps?customerId={$other->id}")->assertUnprocessable()->assertJsonValidationErrors('customerId');

        // The websites of the customers of a reseller count against the plan of the reseller.
        $reseller = $this->customer($this->plan(['name' => 'Agency', 'features' => ['apps' => 5]]), ['name' => 'Agency Ltd', 'email' => 'it@agency.example', 'role' => 'reseller']);
        $this->customer->update(['reseller_id' => $reseller->id]);
        $this->actingWith($this->user(Role::Reseller, $reseller));
        $this->getJson('/api/v1/apps')->assertOk()->assertJsonPath('meta', ['appsLimit' => 5, 'appsUsed' => 1]);
        $this->getJson("/api/v1/apps?customerId={$this->customer->id}")->assertOk()->assertJsonPath('meta', ['appsLimit' => 5, 'appsUsed' => 1]);
        $this->customer->update(['reseller_id' => null]);

        // An administrator with no customer sees no plan values.
        $this->actingWith($this->user(Role::Administrator));
        $this->getJson('/api/v1/apps')->assertOk()->assertJsonPath('meta', ['appsLimit' => null, 'appsUsed' => null])->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/apps?customerId={$other->id}")->assertOk()->assertJsonPath('meta', ['appsLimit' => 0, 'appsUsed' => 0]);
    }

    public function test_a_new_website_with_an_app_installs_it_with_a_chain_of_jobs(): void
    {
        $pack = $this->pack();
        $this->actingWith($this->user(Role::Owner, $this->customer));

        $response = $this->postJson('/api/v1/websites', $this->input())->assertAccepted()
            ->assertJsonPath('job.action', 'CreateWebsite')
            ->assertJsonPath('app.admin.user', 'olu')
            ->assertJsonPath('app.admin.email', 'olu@news.example')
            ->assertJsonPath('app.admin.url', 'https://news.example/administrator/')
            ->assertJsonPath('website.app.status', 'installing')
            ->assertJsonPath('website.app.adminUrl', 'https://news.example/administrator/')
            ->assertJsonPath('website.maintenance', true)
            ->assertJsonPath('website.runtime.documentRoot', 'public')
            ->assertJsonPath('website.runtime.extensions', ['opcache', 'intl', 'gd', 'zip']);
        $password = $response->json('app.admin.password');
        $this->assertMatchesRegularExpression('/^(?=.*[A-Z])(?=.*[a-z])(?=.*[0-9])[A-Za-z0-9]{24}$/', $password);

        // The panel makes the database and its user on a new MariaDB database server of the
        // customer, on the server of the website.
        $website = Website::findOrFail($response->json('website.id'));
        $database = Database::where('website_id', $website->id)->firstOrFail();
        $this->assertSame([$website->unix_user.'_app', 'mariadb', $this->web->id], [$database->name, $database->engine, $database->databaseServer->server_id]);
        $this->assertDatabaseHas('database_users', ['website_id' => $website->id, 'name' => $database->name, 'access' => 'website']);
        $app = $website->app;
        $this->assertSame([WebsiteApp::INSTALLING, 'joomla', 'Joomla', '6.2.1', '1.0.0', 'frankenphp', 'mariadb', $database->id, 'olu'],
            [$app->status, $app->slug, $app->name, $app->app_version, $app->pack_version, $app->runtime, $app->engine, $app->database_id, $app->admin_user]);
        // The install job waits, encrypted, for the website and the database.
        $values = $app->pending_install['values'];
        $this->assertStringNotContainsString($password, (string) $app->getRawOriginal('pending_install'));
        $this->assertStringNotContainsString($values['secret'], (string) $app->getRawOriginal('secrets'));

        // The environment of the app and of the engine, with the placeholders replaced. Other
        // text in braces stays as it is.
        $this->assertSame([
            'APP_SECRET' => $values['secret'],
            'APP_URL' => 'https://news.example',
            'DB_ENGINE' => 'mariadb',
            'DB_URL' => "mysql://{$database->name}:{$values['databasePassword']}@mariadb.internal:3306/{$database->name}",
            'JWT_SECRET' => $values['secrets']['jwt'],
            'LOG' => '{"level":"info"}',
        ], $website->variables());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $values['secret']);
        $this->assertNotSame($values['secret'], $values['secrets']['jwt']);

        // The new website gets the maintenance page and no default page.
        $create = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame([], WebsiteEdge::forJob($create));
        $this->finish($create, JobState::Succeeded);
        $createDatabase = $this->lastJob(AgentAction::CreateDatabase);
        $this->assertSame([$website->id, $database->name, $database->name, 'website', $values['databasePassword']],
            [$createDatabase->payload['websiteId'], $createDatabase->payload['name'], $createDatabase->payload['user'], $createDatabase->payload['access'], $createDatabase->payload['password']]);
        $this->assertFalse(AgentJob::where('action', AgentAction::InstallApp)->exists());

        $this->finish($createDatabase, JobState::Succeeded);
        $install = $this->lastJob(AgentAction::InstallApp);
        $this->assertSame("Install Joomla on {$website->name}", $install->title);
        $this->assertSame(['websiteId' => $website->id, 'domain' => 'news.example', 'pack' => 'joomla', 'manifestSha256' => hash('sha256', $pack->manifest), 'engine' => 'mariadb', 'values' => [
            'title' => 'Acme news', 'locale' => '', 'timezone' => '', 'adminUser' => 'olu', 'adminEmail' => 'olu@news.example', 'adminPassword' => $password,
            'secret' => $values['secret'], 'secrets' => ['jwt' => $values['secrets']['jwt']], 'databaseHost' => 'mariadb.internal', 'databasePort' => 3306,
            'databaseName' => $database->name, 'databaseUser' => $database->name, 'databasePassword' => $values['databasePassword'],
        ]], $install->payload);
        $this->assertNull($app->fresh()->pending_install);
        $this->assertArrayNotHasKey('password', $createDatabase->fresh()->payload);
        // No table has a password or a secret of the install as plain text (docs/security.md).
        $this->assertSecretsNotInTheDatabase([$password, $values['databasePassword'], $values['secret'], $values['secrets']['jwt']]);

        $this->finish($install, JobState::Succeeded, ['app' => ['version' => '6.2.2']]);
        // The panel does not keep the passwords and the secrets of the job.
        $this->assertArrayNotHasKey('values', $install->fresh()->payload);
        $app->refresh();
        $this->assertSame([WebsiteApp::READY, '6.2.2', null], [$app->status, $app->app_version, $app->error]);
        $this->assertNotNull($app->installed_at);
        // The edge proxy serves the website, and the website has the cron jobs of the app.
        $this->assertFalse(WebsiteEdge::maintenanceOn($website->fresh()));
        $this->assertSame('Turn off maintenance mode', $this->lastJob(AgentAction::SetWebsiteEdge)->title);
        $this->assertSame([['*/15 * * * *', 'php cli/joomla.php scheduler:run']], $website->cronJobs()->get()->map(fn ($c) => [$c->schedule, $c->command])->all());
        $this->assertCount(1, $this->lastJob(AgentAction::SetCronJobs)->payload['cronJobs']);
        $this->getJson("/api/v1/websites/{$website->id}")->assertOk()->assertJsonPath('data.app', [
            'slug' => 'joomla', 'name' => 'Joomla', 'version' => '6.2.2', 'packVersion' => '1.0.0', 'engine' => 'mariadb', 'status' => 'ready', 'error' => null,
            'canContinue' => false, 'adminUser' => 'olu', 'adminUrl' => 'https://news.example/administrator/',
        ]);
        $this->getJson('/api/v1/apps')->assertOk()->assertJsonPath('meta.appsUsed', 1);
    }

    /** @param  list<string>  $secrets */
    private function assertSecretsNotInTheDatabase(array $secrets): void
    {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            $rows = json_encode(DB::table($table)->get()->map(fn ($row) => array_values((array) $row)));
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $rows, "The table {$table} has a secret of the install as plain text.");
            }
        }
    }

    public function test_a_node_app_with_no_database_gets_its_start_command_after_the_install(): void
    {
        $this->nodePack();
        $image = $this->nodeImage();
        $this->actingWith($this->user(Role::Owner, $this->customer));

        // The app has no administrator, so the answer has no password.
        $response = $this->postJson('/api/v1/websites', ['name' => 'notes.example', 'imageId' => $image->id,
            'app' => ['pack' => 'notes', 'engine' => 'none', 'locale' => 'en_GB', 'timezone' => 'Europe/London']])
            ->assertAccepted()->assertJsonPath('app', ['admin' => null])
            ->assertJsonPath('website.command', 'npm start')
            ->assertJsonPath('website.runtime.documentRoot', '.');
        $website = Website::findOrFail($response->json('website.id'));
        $this->assertSame(['DATA' => 'sqlite:data/app.db', 'LANG' => 'en_GB', 'TZ' => 'Europe/London'], $website->variables());
        $this->assertSame(0, Database::where('website_id', $website->id)->count());

        $this->finish(AgentJob::findOrFail($response->json('job.id')), JobState::Succeeded);
        $this->assertFalse(AgentJob::where('action', AgentAction::CreateDatabase)->exists());
        $install = $this->lastJob(AgentAction::InstallApp);
        $values = $install->payload['values'];
        $this->assertSame(['', '', 0, '', '', '', ''], [$values['title'], $values['adminPassword'], $values['databasePort'], $values['databaseHost'], $values['databaseName'], $values['databaseUser'], $values['databasePassword']]);
        // An empty map is not in the job.
        $this->assertArrayNotHasKey('secrets', $values);

        $this->finish($install, JobState::Succeeded, ['app' => ['version' => '2.0.0']]);
        $website->refresh();
        $this->assertSame(['exec node server.js', null], [$website->command, $website->install_command]);
        $this->assertSame(0, $website->cronJobs()->count());
        $this->assertFalse(AgentJob::where('action', AgentAction::SetCronJobs)->exists());
    }

    public function test_the_install_job_has_the_domain_that_the_customer_did_not_verify_yet(): void
    {
        $this->pack();
        $this->actingWith($this->user(Role::Owner, $this->customer));

        // The customer has no DNS zone in the panel, so the domain is not verified, and the
        // agent does not get it with the website (CF-03).
        $response = $this->postJson('/api/v1/websites', $this->input())->assertAccepted();
        $website = Website::findOrFail($response->json('website.id'));
        $this->assertNull($website->domains()->firstOrFail()->verified_at);
        $create = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame([], $create->payload['website']['domains']);

        // The install job gives the agent the address of the app.
        $this->finish($create, JobState::Succeeded);
        $this->finish($this->lastJob(AgentAction::CreateDatabase), JobState::Succeeded);
        $this->assertSame('news.example', $this->lastJob(AgentAction::InstallApp)->payload['domain']);
    }

    public function test_the_panel_refuses_an_app_that_cannot_work(): void
    {
        $this->pack();
        $this->actingWith($this->user(Role::Owner, $this->customer));
        $cases = [
            'an unknown app' => [$this->input(['pack' => 'drupal']), 'app.pack'],
            'no title' => [$this->input(['title' => null]), 'app.title'],
            'a field that the app does not ask for' => [$this->input(['locale' => 'en_GB']), 'app.locale'],
            'a key that the input does not have' => [$this->input(['password' => 'x']), 'app'],
            'a title with a bidirectional control' => [$this->input(['title' => "Acme \u{202E}news"]), 'app.title'],
            'a title that starts with -' => [$this->input(['title' => '-news']), 'app.title'],
            'the administrator admin' => [$this->input(['adminUser' => 'Admin']), 'app.adminUser'],
            'an engine that the app does not have' => [$this->input(['engine' => 'valkey']), 'app.engine'],
            'the engine none of an app with a database' => [$this->input(['engine' => 'none']), 'app.engine'],
            'an image that is not a runtime of the app' => [$this->input([], ['imageId' => $this->nodeImage()->id]), 'imageId'],
            'a version that the app does not have' => [$this->input([], ['imageId' => $this->image(['name' => 'FrankenPHP · PHP 8.3', 'php_version' => '8.3', 'reference' => 'ghcr.io/x/php8.3'])->id]), 'imageId'],
            'WordPress and an app' => [$this->input([], ['wordpress' => ['title' => 'Blog', 'adminUser' => 'olu', 'adminEmail' => 'olu@news.example']]), 'app'],
            'a start command' => [$this->input([], ['command' => 'php -S 0.0.0.0:8080']), 'app'],
            'a document root' => [$this->input([], ['documentRoot' => 'web']), 'app'],
            'a private website' => [$this->input([], ['kind' => 'private', 'name' => 'news']), 'kind'],
        ];
        foreach ($cases as $case => [$input, $field]) {
            $this->postJson('/api/v1/websites', $input)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->assertSame(0, Website::count(), 'The panel made a website for a request that it refused.');

        // A token with no access to the databases cannot make the database of the app.
        $this->actingWith($this->user(Role::Owner, $this->customer), ['websites:write']);
        $this->postJson('/api/v1/websites', $this->input())->assertForbidden();
        $this->assertSame(0, Website::count());
    }

    public function test_the_plan_and_the_server_must_permit_the_app(): void
    {
        $this->pack();
        $this->actingWith($owner = $this->user(Role::Owner, $this->customer));
        $refused = function (string $message) {
            $this->postJson('/api/v1/websites', $this->input())->assertUnprocessable()->assertJsonPath('errors.app.0', $message);
            $this->assertSame(0, Website::count());
        };
        $plan = $this->customer->plan;

        $plan->update(['limits' => [...$plan->limits, 'memoryBytes' => 128 * 1024 ** 2]]);
        $refused('The app Joomla needs a memory limit of 256 MiB. The Business plan gives 128 MiB.');
        $plan->update(['limits' => [...$plan->limits, 'memoryBytes' => 2 * 1024 ** 3, 'diskBytes' => 512 * 1024 ** 2]]);
        $refused('The app Joomla needs a disk limit of 1024 MiB. The Business plan gives 512 MiB.');
        $plan->update(['limits' => [...$plan->limits, 'diskBytes' => 20 * 1024 ** 3], 'php_extensions' => ['opcache', 'intl']]);
        $refused('The app Joomla needs the PHP extensions gd, zip. The Business plan does not include them.');
        $plan->update(['php_extensions' => ['opcache', 'intl', 'gd', 'zip']]);

        // The plan limit of the websites with an app.
        $plan->update(['features' => ['apps' => 0]]);
        $refused('The Business plan allows 0 websites with an app.');
        $plan->update(['features' => ['apps' => 1]]);
        $this->postJson('/api/v1/websites', $this->input())->assertAccepted();
        $this->postJson('/api/v1/websites', $this->input([], ['name' => 'blog.example']))->assertUnprocessable()
            ->assertJsonPath('errors.app.0', 'The Business plan allows 1 website with an app.');
        $this->assertSame(1, Website::count());
        Website::query()->delete();

        // The websites of the customers of a reseller count against the plan of the reseller.
        $plan->update(['features' => ['apps' => 5]]);
        $reseller = $this->customer($this->plan(['name' => 'Agency', 'features' => ['apps' => 0]]), ['name' => 'Agency Ltd', 'email' => 'it@agency.example', 'role' => 'reseller']);
        $this->customer->update(['reseller_id' => $reseller->id]);
        // The owner signs in again, so that the panel reads the new reseller of the account.
        $this->actingWith($owner->fresh());
        $refused('The plan of Agency Ltd allows 0 websites with an app in total.');
        $this->customer->update(['reseller_id' => null]);
        $this->actingWith($owner->fresh());

        // The agent must install apps and have the version of the pack that the panel has. Only
        // an administrator can select a different server.
        $this->web->update(['agent_features' => []]);
        $refused("The agent on the server {$this->web->name} cannot install apps yet. Ask your provider.");
        $this->web->update(['agent_features' => [Apps::FEATURE], 'agent_packs' => []]);
        $refused("The agent on the server {$this->web->name} does not have the pack joomla yet. The panel sends the packs to each web server: wait for the server to load the pack, or ask your provider.");
        $this->web->update(['agent_packs' => [['slug' => 'joomla', 'version' => '0.9.0']]]);
        $refused("The agent on the server {$this->web->name} does not have the pack joomla yet. The panel sends the packs to each web server: wait for the server to load the pack, or ask your provider.");

        $this->actingWith($this->user(Role::Administrator));
        $this->postJson('/api/v1/websites', $this->input([], ['customerId' => $this->customer->id]))->assertUnprocessable()
            ->assertJsonPath('errors.app.0', "The agent on the server {$this->web->name} does not have the pack joomla yet. The panel sends the packs to each web server: wait for the server to load the pack, or select a different server.");
        $this->web->update(['agent_features' => []]);
        $this->postJson('/api/v1/websites', $this->input([], ['customerId' => $this->customer->id]))->assertUnprocessable()
            ->assertJsonPath('errors.app.0', "The agent on the server {$this->web->name} cannot install apps. Update the agent of the server, or select a different server.");
        $this->assertSame(0, Website::count());
    }

    public function test_placement_selects_a_server_that_can_install_the_app(): void
    {
        $this->pack();
        $other = $this->customer(null, ['name' => 'Other Ltd', 'email' => 'it@other.example']);
        // web-1 has more websites. web-2 has an agent that cannot install apps, and web-3 has a
        // different version of the pack.
        foreach (['a', 'b', 'c'] as $name) {
            $this->website($other, $this->web, $this->php84, "{$name}.other.example");
        }
        $old = $this->server(['name' => 'web-2', 'agent_packs' => [['slug' => 'joomla', 'version' => '1.0.0']]]);
        foreach (['d', 'e'] as $name) {
            $this->website($other, $old, $this->php84, "{$name}.other.example");
        }
        $this->server(['name' => 'web-3', 'agent_features' => [Apps::FEATURE], 'agent_packs' => [['slug' => 'joomla', 'version' => '0.9.0']]]);
        $this->actingWith($this->user(Role::Owner, $this->customer));

        $response = $this->postJson('/api/v1/websites', $this->input())->assertAccepted();
        $this->assertSame($this->web->id, Website::findOrFail($response->json('website.id'))->server_id);
        // A website with no app goes to the server with the fewest websites.
        $response = $this->postJson('/api/v1/websites', ['name' => 'plain.example', 'imageId' => $this->php84->id])->assertAccepted();
        $this->assertNotSame($this->web->id, Website::findOrFail($response->json('website.id'))->server_id);

        // No server can install the app: the customer cannot select a server.
        $this->web->update(['agent_features' => []]);
        $this->postJson('/api/v1/websites', $this->input([], ['name' => 'blog.example']))->assertUnprocessable()
            ->assertJsonPath('errors.app.0', 'The agent on the server web-3 does not have the pack joomla yet. The panel sends the packs to each web server: wait for the server to load the pack, or ask your provider.');
    }

    public function test_a_failed_job_stops_the_install(): void
    {
        $this->pack();
        $this->actingWith($this->user(Role::Owner, $this->customer));

        // The database cannot be made.
        $response = $this->postJson('/api/v1/websites', $this->input())->assertAccepted();
        $website = Website::findOrFail($response->json('website.id'));
        $this->finish(AgentJob::findOrFail($response->json('job.id')), JobState::Succeeded);
        $this->finish($this->lastJob(AgentAction::CreateDatabase), JobState::Failed, [], 'the database server did not start');
        $app = $website->app()->firstOrFail();
        $this->assertSame([WebsiteApp::FAILED, 'the database server did not start', null], [$app->status, $app->error, $app->pending_install]);
        $this->assertFalse(AgentJob::where('action', AgentAction::InstallApp)->exists());
        $this->assertTrue(WebsiteEdge::maintenanceOn($website->fresh()));

        // A command of the app fails. The agent stopped the website, and the panel shows the end
        // of the output. The maintenance mode stays on.
        $response = $this->postJson('/api/v1/websites', $this->input([], ['name' => 'blog.example']))->assertAccepted();
        $website = Website::findOrFail($response->json('website.id'));
        $this->finish(AgentJob::findOrFail($response->json('job.id')), JobState::Succeeded);
        $this->finish($this->lastJob(AgentAction::CreateDatabase), JobState::Succeeded);
        $install = $this->lastJob(AgentAction::InstallApp);
        $error = "Set up the app: the setup command 1 failed with the exit status 1:\nError: the database connection failed.\nPassword: [hidden]";
        $this->finish($install, JobState::Failed, [], $error);
        $this->assertSame([WebsiteApp::FAILED, $error], [$website->app->fresh()->status, $website->app->fresh()->error]);
        $this->assertArrayNotHasKey('values', $install->fresh()->payload);
        $website->refresh();
        $this->assertSame('stopped', $website->status->value);
        $this->assertTrue(WebsiteEdge::maintenanceOn($website));
        $this->assertSame(0, $website->cronJobs()->count());
        $this->getJson("/api/v1/websites/{$website->id}")->assertOk()->assertJsonPath('data.app.status', 'failed')->assertJsonPath('data.app.error', $error);

        // An error that shows the server from the inside is the name of the step.
        $response = $this->postJson('/api/v1/websites', $this->input([], ['name' => 'docs.example']))->assertAccepted();
        $website = Website::findOrFail($response->json('website.id'));
        $this->finish(AgentJob::findOrFail($response->json('job.id')), JobState::Failed, [], 'podman pull: dial tcp 10.0.0.1:443: connection refused');
        $this->assertSame('The step "Create Unix user" failed on the server. Your provider can see the details.', $website->app()->firstOrFail()->error);
        $this->assertFalse(AgentJob::where('action', AgentAction::CreateDatabase)->where('website_id', $website->id)->exists());
    }

    /** Makes a website with the app, and gives its install job. */
    private function installJob(string $name): AgentJob
    {
        $response = $this->postJson('/api/v1/websites', $this->input([], ['name' => $name]))->assertAccepted();
        $this->finish(AgentJob::findOrFail($response->json('job.id')), JobState::Succeeded);
        $this->finish($this->lastJob(AgentAction::CreateDatabase), JobState::Succeeded);

        return $this->lastJob(AgentAction::InstallApp);
    }

    public function test_the_error_of_a_command_keeps_the_end_of_its_output(): void
    {
        $this->pack();
        $this->actingWith($this->user(Role::Owner, $this->customer));

        // The output of npm has a URL and a path in /tmp/. It comes from the container of the
        // website, so the customer sees it.
        $install = $this->installJob('news.example');
        $error = "Build the app: the build command 1 failed with the exit status 1: npm error code E404\n"
            ."npm error 404 Not Found - GET https://registry.npmjs.org/left-padd - Not found\n"
            .'npm error A complete log of this run can be found in: /tmp/.npm/_logs/2026-12-06T10_00_00_000Z-debug-0.log';
        $this->finish($install, JobState::Failed, [], $error);
        $this->assertSame($error, $install->website->app->fresh()->error);

        // The other errors of the install are the public error of the job.
        $install = $this->installJob('blog.example');
        app(JobOutcome::class)->progress($install, 1);
        $this->finish($install, JobState::Failed, [], 'Download the archives: GET https://example.com/joomla.tar.gz: dial tcp 10.0.0.5:443: connection refused');
        $this->assertSame('The step "Download the archives" failed on the server. Your provider can see the details.', $install->website->app->fresh()->error);
        $install = $this->installJob('docs.example');
        $this->finish($install, JobState::Failed, [], "Check the app: the app did not answer\nthe last answer: 502");
        $this->assertSame('Check the app: the app did not answer', $install->website->app->fresh()->error);
        // podman failed, not the command: the text comes from the host.
        $install = $this->installJob('shop.example');
        app(JobOutcome::class)->progress($install, 6);
        $this->finish($install, JobState::Failed, [], 'Set up the app: the setup command 1 did not start in the container of the website: Error: open /srv/cloudfactory/homes/u_ab12/.cf-app/setup.env: no such file or directory');
        $this->assertSame('The step "Set up the app" failed on the server. Your provider can see the details.', $install->website->app->fresh()->error);
        // A command can give the status 125 itself.
        $install = $this->installJob('wiki.example');
        $error = "Build the app: the build command 1 failed with the exit status 125: xargs: php: terminated by signal 9\n/tmp/build.log";
        $this->finish($install, JobState::Failed, [], $error);
        $this->assertSame($error, $install->website->app->fresh()->error);
    }

    public function test_a_refused_install_job_does_not_stop_the_website(): void
    {
        $this->pack();
        $this->actingWith($this->user(Role::Owner, $this->customer));
        $install = $this->installJob('news.example');
        $website = $install->website;
        $this->assertSame('running', $website->fresh()->status->value);

        // The agent refused the job, so it did not stop the container.
        app(JobOutcome::class)->finish($install, JobState::Failed, 'The server refused the job: the pack joomla of this server is a different version; send the packs again');
        $this->assertNull($install->fresh()->started_at);
        $this->assertSame(WebsiteApp::FAILED, $website->app->fresh()->status);
        $this->assertSame('running', $website->fresh()->status->value);
        $this->assertTrue(WebsiteEdge::maintenanceOn($website->fresh()));
    }

    public function test_the_install_continues_when_the_website_is_made_again(): void
    {
        $this->pack();
        $this->actingWith($this->user(Role::Owner, $this->customer));
        $response = $this->postJson('/api/v1/websites', $this->input())->assertAccepted();
        $website = Website::findOrFail($response->json('website.id'));
        $values = $website->app->pending_install['values'];

        // The website is not made. The install job stays for "Try again".
        $this->finish(AgentJob::findOrFail($response->json('job.id')), JobState::Failed, [], 'registry gave status 503');
        $app = $website->app()->firstOrFail();
        $this->assertSame([WebsiteApp::FAILED, 'registry gave status 503'], [$app->status, $app->error]);
        $this->assertNotNull($app->pending_install);
        $this->assertSame('failed', $website->fresh()->status->value);
        $this->getJson("/api/v1/websites/{$website->id}")->assertJsonPath('data.app.canContinue', true);

        $this->postJson("/api/v1/websites/{$website->id}/retry")->assertAccepted()->assertJsonPath('website.app.status', 'installing')
            ->assertJsonPath('website.app.error', null);
        $this->finish($this->lastJob(AgentAction::CreateWebsite), JobState::Succeeded);
        // The chain makes the database of the website, and installs the app.
        $createDatabase = $this->lastJob(AgentAction::CreateDatabase);
        $this->assertSame([$website->id, $values['databaseName'], $values['databasePassword']],
            [$createDatabase->payload['websiteId'], $createDatabase->payload['name'], $createDatabase->payload['password']]);
        $this->assertSame(1, Database::where('website_id', $website->id)->count());
        $this->finish($createDatabase, JobState::Succeeded);
        $install = $this->lastJob(AgentAction::InstallApp);
        $this->assertSame([$website->id, $values['adminPassword']], [$install->payload['websiteId'], $install->payload['values']['adminPassword']]);
        $this->finish($install, JobState::Succeeded, ['app' => ['version' => '6.2.1']]);
        $this->assertSame(WebsiteApp::READY, $app->fresh()->status);

        // A website with an app that is ready is made again with no install.
        $website->update(['status' => WebsiteStatus::Failed]);
        $this->postJson("/api/v1/websites/{$website->id}/retry")->assertAccepted()->assertJsonPath('website.app.status', 'ready');

        // When the pack changed after the failure, the agent would refuse the install job. The
        // website is made again with no install.
        $response = $this->postJson('/api/v1/websites', $this->input([], ['name' => 'blog.example']))->assertAccepted();
        $other = Website::findOrFail($response->json('website.id'));
        $this->finish(AgentJob::findOrFail($response->json('job.id')), JobState::Failed, [], 'registry gave status 503');
        $pack = $other->app->pack;
        $pack->update(['manifest' => $this->manifest([], ['version' => '1.1.0'])]);
        $this->getJson("/api/v1/websites/{$other->id}")->assertJsonPath('data.app.canContinue', false);
        $this->postJson("/api/v1/websites/{$other->id}/retry")->assertAccepted()->assertJsonPath('website.app.status', 'failed')
            ->assertJsonPath('website.app.error', 'The app pack changed after the panel could not make the website. Remove the website, then install the app again.');
        $this->assertNull($other->app()->firstOrFail()->pending_install);
        $this->finish($this->lastJob(AgentAction::CreateWebsite), JobState::Succeeded);
        $this->assertFalse(AgentJob::where('website_id', $other->id)->whereIn('action', [AgentAction::CreateDatabase, AgentAction::InstallApp])->exists());
    }

    public function test_the_panel_refuses_a_staging_copy_wordpress_a_runtime_and_a_pack_change_of_an_app_website(): void
    {
        $pack = $this->pack();
        $this->actingWith($this->user(Role::Owner, $this->customer));
        $response = $this->postJson('/api/v1/websites', $this->input())->assertAccepted();
        $website = Website::findOrFail($response->json('website.id'));

        $this->postJson("/api/v1/websites/{$website->id}/staging")->assertUnprocessable()
            ->assertJsonPath('errors.website.0', 'The panel does not make a staging copy of an app website.');
        // WordPress does not go on an app website.
        $this->postJson("/api/v1/websites/{$website->id}/wordpress", ['title' => 'Blog', 'adminUser' => 'olu', 'adminEmail' => 'olu@news.example', 'locale' => 'en_GB'])
            ->assertUnprocessable()->assertJsonPath('errors.wordpress.0', 'This website has the app Joomla. Install WordPress on a different website.');

        // The runtime changes only to a runtime and a version of the app.
        $php83 = $this->image(['name' => 'FrankenPHP · PHP 8.3', 'php_version' => '8.3', 'reference' => 'ghcr.io/x/php8.3']);
        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $php83->id])->assertUnprocessable()
            ->assertJsonPath('errors.imageId.0', 'The app Joomla needs FrankenPHP 8.5 or 8.4, or Apache + PHP-FPM 8.5 or 8.4.');
        $apache = $this->image(['name' => 'Apache + PHP-FPM · PHP 8.5', 'family' => 'apache-php-fpm', 'php_version' => '8.5', 'reference' => 'ghcr.io/x/apache-php8.5']);
        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $apache->id])->assertAccepted();

        // The pack stays while the install runs.
        $this->actingWith($this->user(Role::Administrator));
        $this->deleteJson("/api/v1/packs/{$pack->id}")->assertUnprocessable()
            ->assertJsonPath('errors.pack.0', 'An install of this app runs now. Try again when it ends.');
        Setting::put('packs.developer_mode', true);
        $this->web->update(['agent_version' => config('cloudfactory.agent.latest_version')]);
        try {
            Packs::check($this->manifest([], ['version' => '1.1.0']), null, $pack);
            $this->fail('The panel accepted a new version of the pack during an install.');
        } catch (ValidationException $e) {
            $this->assertSame(['manifest' => ['An install of this app runs now. Try again when it ends.']], $e->errors());
        }

        // After the install, the pack can change.
        $website->app->update(['status' => WebsiteApp::READY]);
        $this->assertSame('1.1.0', Packs::check($this->manifest([], ['version' => '1.1.0']), null, $pack)[0]['version']);
        $this->deleteJson("/api/v1/packs/{$pack->id}")->assertNoContent();
        $this->assertNull($website->app->fresh()->pack_id);
    }
}
