<?php

namespace Tests\Feature;

use App\Console\Commands\DemoFixtures;
use App\Demo\DemoAgentClient;
use App\Demo\Fixtures;
use App\Demo\RunDemoJob;
use App\Enums\JobState;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\Database;
use App\Models\Image;
use App\Models\MailDomain;
use App\Models\Server;
use App\Models\Setting;
use App\Models\User;
use App\Models\Website;
use App\Providers\DemoServiceProvider;
use App\Services\AgentClient;
use App\Services\JobOutcome;
use App\Services\PanelUpdates;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The demonstration mode: the sample data, and the demo agent that completes each job. */
class DemoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['demo.enabled' => true, 'demo.step_ms' => 0]);
        // The demo agent connects to no server.
        Http::preventStrayRequests();
    }

    /** Does the work of the queue for one job: the panel sends it, and the demo agent runs it. */
    private function runJob(string $jobId): AgentJob
    {
        (new SendJobToAgent($jobId))->handle(app(AgentClient::class));
        (new RunDemoJob($jobId))->handle(app(JobOutcome::class));

        return AgentJob::findOrFail($jobId);
    }

    private function signInAs(string $email): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingWith(User::where('email', $email)->firstOrFail());
    }

    public function test_the_mode_is_off_by_default_and_on_a_production_panel(): void
    {
        $this->assertInstanceOf(DemoAgentClient::class, app(AgentClient::class));

        config(['demo.enabled' => false]);
        $this->assertNotInstanceOf(DemoAgentClient::class, app(AgentClient::class));

        config(['demo.enabled' => true]);
        $this->app->detectEnvironment(fn () => 'production');
        $this->assertFalse(DemoServiceProvider::enabled());
        $this->assertNotInstanceOf(DemoAgentClient::class, app(AgentClient::class));
        $this->artisan('demo:reset')->assertFailed();
    }

    public function test_the_sample_data_has_a_user_of_each_role_who_can_sign_in(): void
    {
        $this->seed(DemoSeeder::class);

        foreach (Fixtures::USERS as $role => $email) {
            $this->app['auth']->forgetGuards();
            $token = $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => DemoSeeder::PASSWORD])->assertOk()->json('token');
            $this->app['auth']->forgetGuards();
            $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('role', $role);
        }
        // An example of each state that the pages show.
        $this->assertSame(1, Website::where('status', 'failed')->count());
        $this->assertSame(1, Server::where('state', 'degraded')->count());
        $this->assertTrue(Server::where('reboot_required', true)->exists());
        $this->assertTrue(Image::whereNotNull('available_tag')->exists());
        $this->assertTrue(Database::where('engine', 'valkey')->exists());
    }

    public function test_each_role_sees_only_its_own_part_of_the_sample_data(): void
    {
        $this->seed(DemoSeeder::class);

        $this->signInAs('admin@example.com');
        $this->getJson('/api/v1/websites?perPage=100')->assertOk()->assertJsonCount(16, 'data');
        $this->getJson('/api/v1/servers')->assertOk()->assertJsonCount(4, 'data');
        $this->getJson('/api/v1/mail/domains')->assertOk()->assertJsonCount(4, 'data');

        // The reseller: its own websites and the websites of the customers below it, at all depths.
        $this->signInAs('reseller@example.com');
        $this->assertEqualsCanonicalizing(
            ['northwind.example.com', 'reports.northwind.example.com', 'cornerbakery.example.org', 'harbourbooks.example.net', 'events.harbourbooks.example.net', 'birchflorist.example.org'],
            $this->getJson('/api/v1/websites?perPage=100')->assertOk()->json('data.*.name'),
        );
        $this->getJson('/api/v1/servers')->assertForbidden();
        $this->assertSame(['cornerbakery.example.org', 'harbourbooks.example.net', 'northwind.example.com'], $this->getJson('/api/v1/mail/domains')->assertOk()->json('data.*.name'));

        $this->signInAs('owner@example.com');
        $this->assertSame(['acme.example.com'], $this->getJson('/api/v1/mail/domains')->assertOk()->json('data.*.name'));
        $this->getJson('/api/v1/mail/mailboxes')->assertOk()->assertJsonCount(4, 'data');
        $this->getJson('/api/v1/mail/aliases')->assertOk()->assertJsonCount(2, 'data');
        $names = $this->getJson('/api/v1/websites?perPage=100')->assertOk()->json('data.*.name');
        // The websites of Acme and the preview of a pull request of its API.
        $this->assertCount(9, $names);
        $this->assertSame(['orders-1c16.internal', 'queue-00b1.internal'], array_values(array_filter($names, fn ($n) => ! str_ends_with($n, 'acme.example.com'))));
    }

    public function test_the_demo_agent_completes_the_email_of_a_new_domain(): void
    {
        $this->seed(DemoSeeder::class);
        $this->signInAs('owner@example.com');

        $response = $this->postJson('/api/v1/mail/domains', ['name' => 'shop.acme.example.com'])->assertStatus(202);
        $domain = $response->json('mailDomain.id');
        $this->runJob($response->json('job.id'));
        $shown = $this->getJson("/api/v1/mail/domains/{$domain}")->assertOk()->assertJsonPath('status', 'active')->assertJsonPath('dnsReady', false)->json();
        $this->assertSame(['mx', 'spf', 'dkim', 'dkim', 'dmarc'], array_column($shown['records'], 'purpose'));
        $this->postJson("/api/v1/mail/domains/{$domain}/check")->assertOk()->assertJsonPath('dnsReady', true);

        $mailbox = $this->postJson('/api/v1/mail/mailboxes', ['domainId' => $domain, 'localPart' => 'orders', 'quotaBytes' => 1024 ** 3])->assertStatus(202);
        $this->assertNotEmpty($mailbox->json('password'));
        $this->runJob($mailbox->json('job.id'));
        $this->getJson('/api/v1/mail/mailboxes?domainId='.$domain)->assertJsonPath('data.0.status', 'active');
        // The demo agent fails the address "fail", to show a failure.
        $failed = $this->postJson('/api/v1/mail/mailboxes', ['domainId' => $domain, 'localPart' => 'fail', 'quotaBytes' => 1024 ** 3])->assertStatus(202);
        $this->assertSame(JobState::Failed, $this->runJob($failed->json('job.id'))->state);
        $this->getJson('/api/v1/mail/mailboxes?domainId='.$domain)->assertJsonPath('data.0.status', 'failed')->assertJsonPath('data.1.status', 'active');
    }

    public function test_the_demo_agent_has_a_delivery_log_with_only_the_entries_of_the_domain(): void
    {
        $this->seed(DemoSeeder::class);
        $this->signInAs('owner@example.com');
        $base = '/api/v1/mail/domains/'.MailDomain::where('name', 'acme.example.com')->value('id').'/logs';

        $logs = $this->getJson("{$base}?limit=50")->assertOk()->assertJsonCount(50, 'entries')->assertJsonPath('partial', false)
            ->assertJsonStructure(['entries' => [['at', 'status', 'event', 'queueId', 'sender', 'recipients', 'account', 'remote', 'code', 'detail', 'size']], 'next', 'readBackTo'])->json();
        $older = $this->getJson("{$base}?limit=50&cursor={$logs['next']}")->assertOk()->json('entries');
        $this->assertLessThanOrEqual($logs['entries'][49]['at'], $older[0]['at']);
        $acme = fn (?string $address) => str_ends_with((string) $address, '@acme.example.com');
        foreach ([...$logs['entries'], ...$older] as $e) {
            $this->assertTrue($acme($e['sender']) || $acme($e['account']) || array_filter($e['recipients'], $acme) === $e['recipients'], 'An entry of a different customer: '.json_encode($e));
        }
        $this->assertSame(['bounced'], array_values(array_unique($this->getJson("{$base}?status=bounced")->assertOk()->json('entries.*.status'))));
        $this->getJson("{$base}?address=info@acme.example.com&q=queued")->assertOk()->assertJsonPath('entries.0.detail', fn (string $d) => str_contains(strtolower($d), 'queued'));
    }

    public function test_the_demo_agent_completes_a_new_website_with_no_server(): void
    {
        $this->seed(DemoSeeder::class);
        $this->signInAs('owner@example.com');
        $image = Image::where('family', 'frankenphp')->first();

        $response = $this->postJson('/api/v1/websites', ['name' => 'blog.acme.example.com', 'application' => 'WordPress', 'imageId' => $image->id])->assertStatus(202);
        $this->assertSame('starting', $response->json('website.status'));

        $job = $this->runJob($response->json('job.id'));
        $this->assertSame(JobState::Succeeded, $job->state);
        $this->assertSame(count($job->steps), $job->step);
        $website = Website::findOrFail($response->json('website.id'));
        $this->assertSame('running', $website->status->value);
        $this->assertTrue((bool) $website->domains()->first()->dns_points_here);
        $this->assertNotNull($website->usage);
    }

    public function test_the_demo_agent_fails_a_website_with_a_name_that_starts_with_fail(): void
    {
        $this->seed(DemoSeeder::class);
        $this->signInAs('owner@example.com');
        $image = Image::where('family', 'frankenphp')->first();

        $response = $this->postJson('/api/v1/websites', ['name' => 'fail.acme.example.com', 'application' => 'Website', 'imageId' => $image->id])->assertStatus(202);
        $job = $this->runJob($response->json('job.id'));

        $this->assertSame(JobState::Failed, $job->state);
        $this->assertSame(2, $job->step);
        $this->assertStringContainsString('status 503', $job->error);
        $this->assertSame('failed', Website::findOrFail($response->json('website.id'))->status->value);
    }

    public function test_the_demo_agent_gives_the_results_that_the_panel_records(): void
    {
        $this->seed(DemoSeeder::class);
        $this->signInAs('owner@example.com');
        $website = Website::where('name', 'acme.example.com')->firstOrFail();
        $snapshots = $website->snapshots()->count();

        $backup = $this->postJson("/api/v1/websites/{$website->id}/snapshots")->assertStatus(202)->json('job.id');
        $this->assertSame(JobState::Succeeded, $this->runJob($backup)->state);
        $this->assertSame($snapshots + 1, $website->snapshots()->count());

        // Valkey: the agent gives the database number. The numbers 1, 2 and 3 are in use on this server.
        $database = $this->postJson("/api/v1/websites/{$website->id}/databases", ['engine' => 'valkey', 'name' => 'sessions'])->assertStatus(202)->json('job.id');
        $this->assertSame(JobState::Succeeded, $this->runJob($database)->state);
        $this->assertSame(4, $website->databases()->where(['engine' => 'valkey', 'name' => $website->unix_user.'_sessions'])->value('number'));

        // The object cache of WordPress: the agent deactivates the plugin, and turns it on again
        // with a free number.
        $url = "/api/v1/websites/{$website->id}/wordpress";
        $this->assertSame(JobState::Succeeded, $this->runJob($this->patchJson($url, ['objectCache' => false])->assertStatus(202)->json('job.id'))->state);
        $this->getJson($url)->assertJsonPath('wordpress.objectCache.on', false)
            ->assertJsonPath('wordpress.plugins', fn (array $p) => collect($p)->firstWhere('name', 'redis-cache')['status'] === 'inactive');
        $this->assertSame(JobState::Succeeded, $this->runJob($this->patchJson($url, ['objectCache' => true])->assertStatus(202)->json('job.id'))->state);
        $this->getJson($url)->assertJsonPath('wordpress.objectCache.on', true)->assertJsonPath('wordpress.objectCache.database', $website->unix_user.'_wpcache');
        $this->assertSame(3, $website->databases()->where(['engine' => 'valkey', 'name' => $website->unix_user.'_wpcache'])->value('number'));

        $failed = $this->postJson("/api/v1/websites/{$website->id}/databases", ['engine' => 'mariadb', 'name' => 'will_fail'])->assertStatus(202)->json('job.id');
        $this->assertSame(JobState::Failed, $this->runJob($failed)->state);
        $this->assertFalse($website->databases()->where('name', 'like', '%_will_fail')->exists());
    }

    public function test_the_demo_agent_answers_the_connection_check_and_the_server_jobs(): void
    {
        $this->seed(DemoSeeder::class);
        $this->signInAs('admin@example.com');
        $server = Server::where('name', 'web-2')->firstOrFail();

        $this->postJson("/api/v1/servers/{$server->id}/check-connection")->assertOk()->assertJsonPath('connectionError', null);

        $updates = $this->postJson("/api/v1/servers/{$server->id}/install-updates", ['policy' => 'all'])->assertStatus(202)->json('job.id');
        $this->assertSame(JobState::Succeeded, $this->runJob($updates)->state);
        // The policy "all" keeps the held container tools (FR-1113).
        $this->assertSame(['podman'], array_column($server->fresh()->pending_updates, 'name'));
    }

    /** G20: the demo agent runs each stage of an update of the panel, and the new agent reports. */
    public function test_the_demo_agent_updates_the_panel(): void
    {
        $this->seed(DemoSeeder::class);
        config(['cloudfactory.agent.latest_version' => DemoSeeder::AGENT]);
        $this->signInAs('admin@example.com');
        $release = $this->getJson('/api/v1/panel/update')->assertOk()->assertJsonPath('blocked', null)->json('release.version');

        $jobId = $this->postJson('/api/v1/panel/update', ['version' => $release])->assertStatus(202)->json('job.id');
        $actions = [];
        while ($jobId !== null && count($actions) < 5) {
            $job = $this->runJob($jobId);
            $this->assertSame(JobState::Succeeded, $job->state);
            $actions[] = $job->action->value;
            $jobId = Setting::get(PanelUpdates::SETTING)['jobId'];
            if ($jobId === $job->id) {
                break;
            }
        }
        $this->assertSame(['CheckPanelUpdate', 'BackupPanel', 'UpdateAgent', 'UpdatePanel'], $actions);
        $this->getJson('/api/v1/panel/update')->assertJsonPath('update.state', 'done')->assertJsonPath('update.toVersion', $release);
    }

    /**
     * The tests of the web panel use files with the answers of the API. This test fails when an
     * answer has a field that the files do not have, or the reverse. Then run
     * "php artisan demo:fixtures", and correct the web panel if its tests fail.
     */
    public function test_the_fixtures_of_the_web_panel_agree_with_the_api(): void
    {
        foreach (DemoFixtures::all() as $role => $answers) {
            $directory = base_path("../web/src/test/fixtures/{$role}");
            $this->assertDirectoryExists($directory, 'Run "php artisan demo:fixtures".');
            $saved = Fixtures::read($directory);
            ksort($answers);

            $this->assertSame(array_keys($saved), array_keys($answers), "The requests of the {$role} fixtures changed. Run \"php artisan demo:fixtures\".");
            foreach ($answers as $request => $answer) {
                $this->assertSame(
                    Fixtures::structure($saved[$request]),
                    Fixtures::structure($answer),
                    "The answer to \"{$request}\" for the {$role} changed. Run \"php artisan demo:fixtures\".",
                );
            }
        }
    }

    /** One path on each line in alphabetical order: two pull requests that add paths do not conflict. */
    public function test_the_fixture_paths_are_in_alphabetical_order(): void
    {
        foreach ([Fixtures::PATHS, Fixtures::WEBSITE_PATHS, array_keys(Fixtures::RECORD_PATHS)] as $paths) {
            $sorted = $paths;
            sort($sorted, SORT_STRING);
            $this->assertSame($sorted, $paths, 'Put the paths of Fixtures in alphabetical order.');
        }
    }

    /** The live view of the web panel asks for the new entries each 3 seconds. */
    public function test_a_search_for_new_entries_gets_requests_of_the_last_second(): void
    {
        $this->seed(DemoSeeder::class);
        $this->signInAs('owner@example.com');
        $website = Website::where('name', 'api.acme.example.com')->firstOrFail();
        $base = "/api/v1/websites/{$website->id}/logs";
        $from = urlencode('2026-11-14T09:59:30Z');
        // The entries of a search that have a time in a second, for example "2026-11-14T10:00:06".
        $in = fn (string $second, string $path) => array_values(array_filter(
            $this->getJson($path)->assertOk()->json('entries'),
            fn (array $e) => str_starts_with($e['at'], $second),
        ));
        $now = fn (string $query) => $in('2026-11-14T10:00:06', "{$base}?{$query}");
        $requests = fn (array $entries) => count(array_filter($entries, fn (array $e) => $e['source'] === 'access'));

        Carbon::setTestNow(Carbon::parse('2026-11-14 10:00:07.250', 'UTC'));
        $new = $now("from={$from}&limit=500");
        $this->assertContains($requests($new), [1, 2]);
        // Another search in the same second gets the same entries with the same times.
        Carbon::setTestNow(Carbon::parse('2026-11-14 10:00:07.010', 'UTC'));
        $this->assertSame($new, $now("from={$from}&limit=500"));
        Carbon::setTestNow(Carbon::parse('2026-11-14 10:00:07.990', 'UTC'));
        $this->assertSame($new, $now("from={$from}&limit=500"));

        // The other searches do not get them, and the fixtures do not change.
        $this->assertSame([], $now('limit=500'));
        $this->assertSame([], $now('from='.urlencode('2026-11-14T09:00:00Z').'&limit=500'));
        $this->assertSame([], $now("from={$from}&limit=500&summary=1"));
        $early = urlencode('2026-11-14T09:40:00Z');
        $next = $this->getJson("{$base}?from={$early}&limit=1&summary=1")->assertOk()->json('next');
        $this->assertSame([], $now("from={$early}&limit=500&cursor={$next}"));

        // The filters apply to them, and the next second has different requests.
        $this->assertSame([], $now("from={$from}&limit=500&q=".urlencode('"no such text"')));
        Carbon::setTestNow(Carbon::parse('2026-11-14 10:00:10.900', 'UTC'));
        $later = $in('2026-11-14T10:00:09', "{$base}?from={$from}&limit=500");
        $this->assertContains($requests($later), [1, 2]);
        $this->assertNotEquals(array_column($new, 'access'), array_column($later, 'access'));

        // The server log gets them too. It has a sample entry in the same second.
        $this->signInAs('admin@example.com');
        $server = Server::where('name', 'web-1')->firstOrFail();
        $log = "/api/v1/servers/{$server->id}/access-log";
        $plain = $in('2026-11-14T10:00:09', "{$log}?limit=500");
        $live = $in('2026-11-14T10:00:09', "{$log}?from={$from}&limit=500");
        $this->assertContains(count(array_filter($live, fn (array $e) => ! in_array($e, $plain, true))), [1, 2]);
        $this->assertCount(count($plain), array_filter($plain, fn (array $e) => in_array($e, $live, true)));
    }

    public function test_the_demo_agent_has_files_logs_cron_jobs_and_deploys(): void
    {
        $this->seed(DemoSeeder::class);
        $this->signInAs('owner@example.com');
        $website = Website::where('name', 'api.acme.example.com')->firstOrFail();
        $base = "/api/v1/websites/{$website->id}";

        // The file manager works on a small tree of files, with no server.
        $this->getJson("{$base}/files")->assertOk()->assertJsonPath('entries.0.name', 'public')->assertJsonPath('entries.0.type', 'directory');
        $this->putJson("{$base}/files/content", ['path' => '/public/hello.txt', 'content' => 'Hello'])->assertOk()->assertJsonPath('file.sizeBytes', 5);
        $this->getJson("{$base}/files/content?path=/public/hello.txt")->assertOk()->assertJsonPath('content', 'Hello')->assertJsonPath('encoding', 'utf8');
        $this->putJson("{$base}/files/content", ['path' => '/public/hello.txt', 'content' => 'x', 'createOnly' => true])->assertStatus(409);
        $this->postJson("{$base}/files/directories", ['path' => '/public/images'])->assertCreated();
        $this->postJson("{$base}/files/move", ['from' => '/public/hello.txt', 'to' => '/public/images/hello.txt'])->assertOk()->assertJsonPath('file.path', '/public/images/hello.txt');
        $this->deleteJson("{$base}/files?path=/public/images")->assertNoContent();
        $this->getJson("{$base}/files/content?path=/public/images/hello.txt")->assertNotFound();

        // The logs have sample entries for the search, the filters and the pages.
        $logs = $this->getJson("{$base}/logs?summary=1&limit=5")->assertOk()->assertJsonCount(5, 'entries')
            ->assertJsonStructure(['entries' => [['at', 'source', 'text', 'access']], 'next', 'summary' => ['total', 'sources', 'statuses', 'topPaths', 'topClients', 'sizeBytes', 'oldest']])->json();
        $older = $this->getJson("{$base}/logs?limit=5&cursor={$logs['next']}")->assertOk()->json('entries');
        $this->assertLessThanOrEqual($logs['entries'][4]['at'], $older[0]['at']);
        $this->getJson("{$base}/logs?status=4xx&method=GET")->assertOk()->assertJsonPath('entries.0.access.status', fn (int $status) => $status >= 400 && $status < 500);
        $this->getJson("{$base}/logs?sources=error&q=php")->assertOk()->assertJsonPath('entries.0.source', 'error')->assertJsonPath('entries.0.access', null);

        // The archive jobs change the files and give a summary. The permissions change at once.
        $job = $this->runJob($this->postJson("{$base}/files/archives", ['paths' => ['/public', '/composer.json'], 'path' => '/site.zip'])->assertAccepted()->json('job.id'));
        $this->assertSame([JobState::Succeeded, 2, 4], [$job->state, $job->result['directories'], $job->result['files']]);
        $this->getJson("{$base}/files")->assertOk()->assertJsonFragment(['name' => 'site.zip', 'path' => '/site.zip']);
        $job = $this->runJob($this->postJson("{$base}/files/extract", ['path' => '/site.zip', 'to' => '/copy'])->assertAccepted()->json('job.id'));
        $this->assertSame(4, $job->result['files']);
        $this->getJson("{$base}/files/content?path=/copy/public/robots.txt")->assertOk()->assertJsonPath('content', "User-agent: *\nAllow: /\n");
        $job = $this->runJob($this->postJson("{$base}/files/extract", ['path' => '/site-2026-10.zip'])->assertAccepted()->json('job.id'));
        $this->assertSame([2, 2], [$job->result['files'], $job->result['directories']]);
        $this->putJson("{$base}/files/permissions", ['path' => '/copy', 'mode' => '0755', 'recursive' => true, 'fileMode' => '0644'])->assertOk()->assertJsonPath('changed', 7);
        $this->getJson("{$base}/files?path=/copy/public")->assertJsonPath('entries.0.mode', '0755')->assertJsonPath('entries.1.mode', '0644');
        $this->putJson("{$base}/files/permissions", ['path' => '/copy', 'mode' => '0644'])->assertStatus(422);

        // "Run now" gives the cron job a result.
        $cron = $website->cronJobs()->firstOrFail();
        $job = $this->runJob($this->postJson("{$base}/cron-jobs/{$cron->id}/run")->assertAccepted()->json('job.id'));
        $this->assertSame([JobState::Succeeded, 0], [$job->state, $cron->fresh()->last_exit_code]);

        // "Run a command" gives a sample output. A command with the word "fail" ends with exit code 1.
        $ran = $this->postJson("{$base}/commands", ['command' => 'php artisan migrate --force'])->assertAccepted()->json();
        $this->assertSame(JobState::Succeeded, $this->runJob($ran['job']['id'])->state);
        $this->getJson("{$base}/commands/{$ran['command']['id']}")->assertJsonPath('command.state', 'done')->assertJsonPath('command.exitCode', 0)
            ->assertJsonPath('command.actor', 'Olu Owner');
        $this->assertStringContainsString('Running migrations', $this->getJson("{$base}/commands/{$ran['command']['id']}")->json('command.output'));
        $ran = $this->postJson("{$base}/commands", ['command' => 'php fail.php'])->json();
        $this->runJob($ran['job']['id']);
        $this->getJson("{$base}/commands/{$ran['command']['id']}")->assertJsonPath('command.exitCode', 1);

        // The demonstration has no terminal relay: the terminal does not open, with a clear reason.
        // The sample session has its commands in the command log and a recording.
        $opened = $this->postJson("{$base}/terminal-sessions", ['cols' => 80, 'rows' => 24])->assertAccepted()->json();
        $this->assertSame(JobState::Failed, $this->runJob($opened['job']['id'])->state);
        $this->getJson("{$base}/terminal-sessions/{$opened['session']['id']}")->assertJsonPath('session.state', 'failed')
            ->assertJsonPath('session.endReason', 'The demonstration has no terminal relay, so the terminal cannot open.');
        $sample = $this->getJson("{$base}/terminal-sessions")->assertJsonCount(2, 'data')->json('data.1');
        $this->assertSame(['ended', 4, true], [$sample['state'], $sample['commandCount'], $sample['hasRecording']]);
        $this->getJson("{$base}/commands?sessionId={$sample['id']}")->assertJsonCount(4, 'data')->assertJsonPath('data.3.command', 'cd storage/logs');
        $this->assertStringContainsString('laravel.log', $this->get("{$base}/terminal-sessions/{$sample['id']}/recording")->assertOk()->getContent());

        // A deploy goes live. A repository with "fail" in its address fails in the build.
        $this->getJson("{$base}/deploy")->assertOk()->assertJsonPath('source.trigger', 'webhook')->assertJsonPath('source.secrets', ['COMPOSER_AUTH', 'SENTRY_AUTH_TOKEN'])->assertJsonCount(6, 'releases');
        $answer = $this->postJson("{$base}/deploy/releases")->assertAccepted()->json();
        $this->assertSame(JobState::Succeeded, $this->runJob($answer['job']['id'])->state);
        $this->getJson("{$base}/deploy")->assertJsonPath('releases.0.id', $answer['release']['id'])->assertJsonPath('releases.0.live', true)->assertJsonPath('releases.0.state', 'ready');
        $this->assertSame("releases/{$answer['release']['id']}/public", $website->fresh()->document_root);

        $this->putJson("{$base}/deploy", ['repository' => 'git@github.com:acme-example/fail.git', 'branch' => 'main'])->assertOk();
        $this->travel(1)->minutes();
        $failed = $this->postJson("{$base}/deploy/releases")->assertAccepted()->json();
        $this->assertSame(JobState::Failed, $this->runJob($failed['job']['id'])->state);
        $this->getJson("{$base}/deploy")->assertJsonPath('releases.0.state', 'failed')->assertJsonPath('releases.1.live', true);
    }
}
