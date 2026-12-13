<?php

namespace Tests\Feature;

use App\Enums\JobState;
use App\Enums\Role;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Image;
use App\Models\ImageScan;
use App\Models\NotificationDelivery;
use App\Models\Release;
use App\Models\Server;
use App\Models\Setting;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\ImageScans;
use App\Services\JobOutcome;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The vulnerability scans of the images (App\Services\ImageScans). */
class ImageScanTest extends TestCase
{
    private const AGENT = 'https://web-1.internal:7443/cloudfactory.agent.v1.AgentService/';

    private const DIGEST = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';

    private const BUILT = 'sha256:2222222222222222222222222222222222222222222222222222222222222222';

    /** The result of the agent for a scan that found four vulnerabilities. */
    private const RESULT = [
        'image' => 'registry.example/acme/shop:2.3.1@'.self::DIGEST,
        'distro' => 'alpine 3.14.10',
        'scanner' => 'grype 0.104.1',
        'databaseBuilt' => '2026-12-06T06:20:04Z',
        'counts' => ['critical' => 2, 'high' => 1, 'medium' => 0, 'low' => 1, 'negligible' => 0, 'unknown' => 0],
        'total' => 4,
        'fixable' => 3,
        'exploited' => 1,
        'truncated' => false,
        'findings' => [
            ['id' => 'CVE-2021-44228', 'severity' => 'critical', 'package' => 'log4j-core', 'version' => '2.14.1', 'type' => 'java-archive', 'fixedIn' => '2.15.0', 'path' => '/srv/app/lib/log4j-core-2.14.1.jar', 'exploited' => true, 'url' => 'https://github.com/advisories/GHSA-jfh8-c2jp-5v3q', 'title' => "Remote code injection\nin Log4j"],
            ['id' => 'CVE-2024-5535', 'severity' => 'Critical', 'package' => 'libssl1.1', 'version' => '1.1.1w-r1', 'type' => 'apk', 'fixedIn' => '', 'path' => '/lib/apk/db/installed', 'exploited' => false, 'url' => 'http://nvd.example/CVE-2024-5535', 'title' => 'A crash in SSL_select_next_proto.'],
            ['id' => 'CVE-2024-9143', 'severity' => 'bad', 'package' => 'libcrypto1.1', 'version' => '1.1.1w-r1', 'type' => 'apk', 'fixedIn' => '1.1.1x-r0', 'path' => '/lib/apk/db/installed', 'exploited' => 'yes', 'url' => 'https://nvd.nist.gov/vuln/detail/CVE-2024-9143', 'title' => ''],
            // Not an ID of a vulnerability.
            ['id' => '../etc', 'severity' => 'low', 'package' => 'x', 'version' => '1', 'type' => 'apk'],
        ],
    ];

    private Customer $customer;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        Http::fake([self::AGENT.'*' => Http::response(['jobId' => 'accepted'])]);
        $this->customer = $this->customer();
        $this->server = $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]);
    }

    private function customImage(array $attributes = []): Image
    {
        return Image::create($attributes + [
            'name' => 'Shop', 'family' => 'custom', 'custom' => true, 'reference' => 'registry.example/acme/shop', 'tag' => '2.3.1',
            'digest' => self::DIGEST, 'policy' => 'manual', 'container_port' => 3000,
        ]);
    }

    private function site(Image $image, string $name = 'shop.example', array $attributes = [], ?Customer $customer = null): Website
    {
        return $this->website($customer ?? $this->customer, $this->server, $image, $name, $attributes);
    }

    public function test_an_administrator_scans_a_custom_image_on_a_website_that_runs_it(): void
    {
        $image = $this->customImage();
        $website = $this->site($image);
        $this->actingWith($this->user());

        $this->getJson('/api/v1/images')->assertOk()->assertJsonPath('data.0.imageScan', null);
        $answer = $this->postJson("/api/v1/images/{$image->id}/scan")->assertAccepted()
            ->assertJsonPath('scan.state', 'running')->assertJsonPath('scan.trigger', 'manual')->assertJsonPath('scan.counts', null)
            ->assertJsonPath('job.action', 'ScanImage')->assertJsonPath('job.title', 'Scan image for vulnerabilities')
            ->assertJsonPath('job.steps', ['Update vulnerability database', 'Scan image'])->json();
        $job = AgentJob::find($answer['job']['id']);
        $this->assertSame($website->id, $job->website_id);
        $this->assertSame([
            'websiteId' => $website->id, 'unixUser' => $website->unix_user, 'image' => 'registry.example/acme/shop:2.3.1',
            'imageDigest' => self::DIGEST, 'imageScanId' => $answer['scan']['id'],
        ], $job->payload);
        (new SendJobToAgent($job->id))->handle(app(AgentClient::class));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/ScanImage') && $r['image'] === 'registry.example/acme/shop:2.3.1' && $r['imageDigest'] === self::DIGEST);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Started image scan', 'target' => 'registry.example/acme/shop:2.3.1']);
        // One scan of a version at a time.
        $this->postJson("/api/v1/images/{$image->id}/scan")->assertConflict();

        app(JobOutcome::class)->finish($job, JobState::Succeeded, null, self::RESULT);
        $scan = $this->getJson("/api/v1/image-scans/{$answer['scan']['id']}")->assertOk()->json();
        // The list has 3 of the 4 vulnerabilities: the panel removed a finding that is not correct.
        $this->assertSame(['done', 4, 3, 1, true], [$scan['state'], $scan['total'], $scan['fixable'], $scan['exploited'], $scan['truncated']]);
        $this->assertSame(['alpine 3.14.10', 'grype 0.104.1', self::DIGEST], [$scan['distro'], $scan['scanner'], $scan['digest']]);
        $this->assertSame('2026-12-06T06:20:04+00:00', $scan['databaseBuiltAt']);
        $this->assertSame(['critical' => 2, 'high' => 1, 'medium' => 0, 'low' => 1, 'negligible' => 0, 'unknown' => 0], $scan['counts']);
        $this->assertSame([
            ['id' => 'CVE-2021-44228', 'severity' => 'critical', 'package' => 'log4j-core', 'version' => '2.14.1', 'type' => 'java-archive', 'fixedIn' => '2.15.0', 'path' => '/srv/app/lib/log4j-core-2.14.1.jar', 'exploited' => true, 'url' => 'https://github.com/advisories/GHSA-jfh8-c2jp-5v3q', 'title' => 'Remote code injection in Log4j'],
            // Only an HTTPS address. No empty texts.
            ['id' => 'CVE-2024-5535', 'severity' => 'critical', 'package' => 'libssl1.1', 'version' => '1.1.1w-r1', 'type' => 'apk', 'fixedIn' => null, 'path' => '/lib/apk/db/installed', 'exploited' => false, 'url' => null, 'title' => 'A crash in SSL_select_next_proto.'],
            ['id' => 'CVE-2024-9143', 'severity' => 'unknown', 'package' => 'libcrypto1.1', 'version' => '1.1.1w-r1', 'type' => 'apk', 'fixedIn' => '1.1.1x-r0', 'path' => '/lib/apk/db/installed', 'exploited' => false, 'url' => 'https://nvd.nist.gov/vuln/detail/CVE-2024-9143', 'title' => null],
        ], $scan['findings']);
        $this->assertNotNull($scan['scannedAt']);
        $this->getJson('/api/v1/images')->assertOk()->assertJsonPath('data.0.imageScan.id', $scan['id'])
            ->assertJsonPath('data.0.imageScan.total', 4)->assertJsonPath('data.0.imageScan.state', 'done');

        // A token for the images only reads the scans of the images of the administrators.
        $this->app['auth']->forgetGuards();
        $token = $this->user()->createToken('Images', ['images:read'], now()->addDay())->plainTextToken;
        $this->withToken($token)->getJson("/api/v1/image-scans/{$scan['id']}")->assertOk();
        $this->app['auth']->forgetGuards();

        // The customer of the website does not see the scans of the images of the administrators.
        $this->actingWith($this->user(Role::Owner, $this->customer));
        $this->getJson("/api/v1/image-scans/{$scan['id']}")->assertNotFound();
        $this->postJson("/api/v1/images/{$image->id}/scan")->assertForbidden();
    }

    public function test_a_scan_needs_a_digest_and_a_website_that_runs_the_current_version(): void
    {
        $this->actingWith($this->user());
        $official = $this->image();
        $this->postJson("/api/v1/images/{$official->id}/scan")->assertNotFound();
        $noDigest = $this->customImage(['digest' => null]);
        $this->site($noDigest);
        $this->postJson("/api/v1/images/{$noDigest->id}/scan")->assertConflict()->assertJsonPath('message', 'The panel does not know the digest of this image. Check the image for updates first.');

        $image = $this->customImage(['name' => 'Shop 2', 'reference' => 'registry.example/acme/shop2']);
        $this->postJson("/api/v1/images/{$image->id}/scan")->assertConflict();
        // A website that runs an older version, a website that the panel could not make, and a
        // website that runs a built image do not run the current version.
        $this->site($image, 'old.example', ['image_pin' => ['digest' => self::BUILT, 'containerPort' => 3000, 'command' => []]]);
        $this->site($image, 'failed.example', ['status' => 'failed']);
        $this->site($image, 'built.example', ['built_image' => ['release' => '01jbuilt', 'containerPort' => 3000]]);
        $this->postJson("/api/v1/images/{$image->id}/scan")->assertConflict()->assertJsonPath('message', 'No website runs the current version of this image. A scan needs a website that runs it and is running or stopped.');
        $stopped = $this->site($image, 'stopped.example', ['status' => 'stopped']);
        $this->postJson("/api/v1/images/{$image->id}/scan")->assertAccepted()->assertJsonPath('job.websiteId', $stopped->id);

        // The scans are off.
        $this->putJson('/api/v1/image-scans/settings', ['enabled' => false])->assertOk()->assertJsonPath('enabled', false);
        ImageScan::query()->update(['state' => ImageScan::DONE]);
        $this->postJson("/api/v1/images/{$image->id}/scan")->assertConflict();
    }

    public function test_a_customer_scans_its_container_image(): void
    {
        $image = $this->customImage(['customer_id' => $this->customer->id]);
        $website = $this->site($image);
        $this->actingWith($this->user(Role::Owner, $this->customer));

        $this->getJson("/api/v1/container-images/{$image->id}")->assertOk()->assertJsonPath('imageScan', null);
        $id = $this->postJson("/api/v1/container-images/{$image->id}/scan")->assertAccepted()->json('scan.id');
        $job = AgentJob::where('website_id', $website->id)->latest()->firstOrFail();
        app(JobOutcome::class)->finish($job, JobState::Succeeded, null, self::RESULT);
        $this->getJson("/api/v1/container-images/{$image->id}")->assertOk()->assertJsonPath('imageScan.id', $id)
            ->assertJsonPath('imageScan.counts.critical', 2);
        $this->getJson('/api/v1/container-images')->assertOk()->assertJsonPath('data.0.imageScan.exploited', 1)->assertJsonPath('imageScansEnabled', true);

        // A failed scan keeps the result of the scan before it.
        $this->postJson("/api/v1/container-images/{$image->id}/scan")->assertAccepted()->assertJsonPath('scan.id', $id);
        $job = AgentJob::where('website_id', $website->id)->latest('id')->firstOrFail();
        app(JobOutcome::class)->finish($job, JobState::Failed, 'the website does not have the image registry.example/acme/shop:2.3.1@'.self::DIGEST, []);
        $scan = $this->getJson("/api/v1/image-scans/{$id}")->assertOk()->json();
        $this->assertSame(['failed', 4], [$scan['state'], $scan['total']]);
        $this->assertStringStartsWith('the website does not have the image', $scan['error']);
        $this->assertCount(3, $scan['findings']);
        // The page of the image shows the failed scan, and the schedule starts it again: no email.
        $this->assertSame(0, NotificationDelivery::where('event', 'job.failed')->count());

        // A different customer does not see the scan or the image.
        $this->actingWith($this->user(Role::Owner, $this->customer(null, ['name' => 'Other', 'email' => 'it@other.example'])));
        $this->getJson("/api/v1/image-scans/{$id}")->assertNotFound();
        $this->postJson("/api/v1/container-images/{$image->id}/scan")->assertNotFound();

        // The image of a suspended customer waits until the suspension ends.
        $this->actingWith($this->user());
        $this->customer->update(['suspended' => true]);
        $this->postJson("/api/v1/container-images/{$image->id}/scan")->assertConflict();
    }

    public function test_a_result_of_an_older_job_does_not_change_the_scan(): void
    {
        $image = $this->customImage();
        $website = $this->site($image);
        [$scan, $old] = app(ImageScans::class)->start($website, ImageScans::subject($website), ImageScan::MANUAL);
        // The schedule starts the scan again, because the first job was lost.
        app(JobOutcome::class)->finish($old, JobState::Failed, 'lost', []);
        [, $new] = app(ImageScans::class)->start($website, ImageScans::subject($website), ImageScan::SCHEDULED);
        app(JobOutcome::class)->finish(AgentJob::find($old->id), JobState::Succeeded, null, self::RESULT);
        $this->assertSame(ImageScan::RUNNING, $scan->fresh()->state);
        app(JobOutcome::class)->finish($new, JobState::Succeeded, null, self::RESULT);
        $this->assertSame([ImageScan::DONE, $new->id, 'scheduled'], [$scan->fresh()->state, $scan->fresh()->agent_job_id, $scan->fresh()->trigger]);
    }

    public function test_the_owner_scans_the_image_that_a_deploy_built(): void
    {
        $website = $this->site($this->customImage(['customer_id' => $this->customer->id]));
        $release = Release::create(['website_id' => $website->id, 'ref' => 'main', 'state' => Release::READY, 'live' => true, 'trigger' => 'manual', 'built_image' => ['id' => self::BUILT, 'containerPort' => 8000]]);
        $plain = Release::create(['website_id' => $website->id, 'ref' => 'main', 'state' => Release::READY, 'trigger' => 'manual']);
        $website->update(['built_image' => ['release' => $release->id, 'containerPort' => 8000]]);
        $this->actingWith($this->user(Role::Owner, $this->customer));

        $base = "/api/v1/websites/{$website->id}/deploy/releases";
        $this->getJson("{$base}/{$release->id}/scan")->assertNotFound();
        $this->postJson("{$base}/{$plain->id}/scan")->assertConflict();
        $id = $this->postJson("{$base}/{$release->id}/scan")->assertAccepted()->json('scan.id');
        $job = AgentJob::where('website_id', $website->id)->latest()->firstOrFail();
        $this->assertSame(['localhost/cf-build:'.$release->id, ''], [$job->payload['image'], $job->payload['imageDigest']]);
        app(JobOutcome::class)->finish($job, JobState::Succeeded, null, self::RESULT);

        $this->getJson("{$base}/{$release->id}/scan")->assertOk()->assertJsonPath('id', $id)->assertJsonPath('digest', self::BUILT);
        $this->getJson("/api/v1/image-scans/{$id}")->assertOk();
        $releases = collect($this->getJson("/api/v1/websites/{$website->id}/deploy")->assertOk()->json('releases'))->keyBy('id');
        $this->assertSame(4, $releases[$release->id]['imageScan']['total']);
        $this->assertNull($releases[$plain->id]['imageScan']);
        Setting::put(ImageScans::SETTING, ['enabled' => false]);
        $this->getJson("/api/v1/websites/{$website->id}/deploy")->assertOk()->assertJsonPath('imageScansEnabled', false);
    }

    public function test_the_schedule_scans_each_version_that_a_website_runs(): void
    {
        $at = Carbon::parse('2026-12-14 10:00', 'UTC');
        Carbon::setTestNow($at);
        $image = $this->customImage();
        $first = $this->site($image, 'a.example');
        // A second website with the same version: one scan.
        $this->site($image, 'b.example');
        // Not scanned: an official image, a website that the panel could not make, and the
        // website of a suspended customer.
        $this->site($this->image(), 'php.example');
        $other = $this->customImage(['name' => 'Other', 'reference' => 'registry.example/acme/other']);
        $this->site($other, 'failed.example', ['status' => 'failed']);
        $suspended = $this->customer(null, ['name' => 'Late', 'email' => 'it@late.example', 'suspended' => true]);
        $this->site($other, 'late.example', [], $suspended);

        $this->artisan('cloudfactory:image-scans')->expectsOutput('Started 1 image scans. Removed 0 old scans.')->assertSuccessful();
        $scan = ImageScan::sole();
        $this->assertSame([$image->id, self::DIGEST, null, $first->id, 'scheduled'], [$scan->image_id, $scan->digest, $scan->customer_id, $scan->website_id, $scan->trigger]);
        // The scan runs: no new scan.
        $this->artisan('cloudfactory:image-scans')->expectsOutput('Started 0 image scans. Removed 0 old scans.')->assertSuccessful();
        app(JobOutcome::class)->finish(AgentJob::where('action', 'ScanImage')->sole(), JobState::Succeeded, null, self::RESULT);

        Carbon::setTestNow($at->copy()->addDays(6));
        $this->artisan('cloudfactory:image-scans')->expectsOutput('Started 0 image scans. Removed 0 old scans.')->assertSuccessful();
        // After 7 days, the database has new vulnerabilities.
        Carbon::setTestNow($at->copy()->addDays(7));
        $this->artisan('cloudfactory:image-scans')->expectsOutput('Started 1 image scans. Removed 0 old scans.')->assertSuccessful();
        app(JobOutcome::class)->finish(AgentJob::where('action', 'ScanImage')->latest('id')->first(), JobState::Failed, 'the database is not there', []);
        // A failed scan starts again after a day.
        Carbon::setTestNow($at->copy()->addDays(7)->addHours(23));
        $this->artisan('cloudfactory:image-scans')->expectsOutput('Started 0 image scans. Removed 0 old scans.')->assertSuccessful();
        Carbon::setTestNow($at->copy()->addDays(8)->addMinute());
        $this->artisan('cloudfactory:image-scans')->expectsOutput('Started 1 image scans. Removed 0 old scans.')->assertSuccessful();

        // The scans are off.
        ImageScan::query()->update(['state' => ImageScan::FAILED, 'updated_at' => now()->subDays(2)]);
        Setting::put(ImageScans::SETTING, ['enabled' => false]);
        $this->artisan('cloudfactory:image-scans')->expectsOutput('The image scans are off.')->assertSuccessful();
        Carbon::setTestNow();
    }

    public function test_the_schedule_starts_a_few_scans_on_each_server_at_a_time(): void
    {
        foreach (range(1, ImageScans::PER_SERVER + 2) as $i) {
            $this->site($this->customImage(['name' => "Image {$i}", 'reference' => "registry.example/acme/app{$i}"]), "app{$i}.example");
        }
        $this->artisan('cloudfactory:image-scans')->expectsOutput('Started '.ImageScans::PER_SERVER.' image scans. Removed 0 old scans.')->assertSuccessful();
        $this->artisan('cloudfactory:image-scans')->expectsOutput('Started 0 image scans. Removed 0 old scans.')->assertSuccessful();
        // "Scan now" has the same limit.
        $waiting = Image::where('name', 'Image '.(ImageScans::PER_SERVER + 1))->sole();
        $this->actingWith($this->user());
        $this->postJson("/api/v1/images/{$waiting->id}/scan")->assertConflict()
            ->assertJsonPath('message', 'The server has '.ImageScans::PER_SERVER.' image scans that wait or run. Wait until a scan is complete.');
        AgentJob::where('action', 'ScanImage')->get()->each(fn (AgentJob $j) => app(JobOutcome::class)->finish($j, JobState::Succeeded, null, self::RESULT));
        $this->artisan('cloudfactory:image-scans')->expectsOutput('Started 2 image scans. Removed 0 old scans.')->assertSuccessful();
    }

    public function test_a_server_that_is_down_gets_no_scan(): void
    {
        $image = $this->customImage();
        $this->site($image);
        $this->server->update(['state' => 'offline']);

        $this->artisan('cloudfactory:image-scans')->expectsOutput('Started 0 image scans. Removed 0 old scans.')->assertSuccessful();
        $this->assertNull(ImageScans::websiteFor($image));
        $this->actingWith($this->user());
        $this->postJson("/api/v1/images/{$image->id}/scan")->assertConflict();

        // A website on a different server runs the same version.
        $other = $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('cd', 32)]);
        $website = $this->website($this->customer, $other, $image, 'two.example');
        $this->artisan('cloudfactory:image-scans')->expectsOutput('Started 1 image scans. Removed 0 old scans.')->assertSuccessful();
        $this->assertSame($website->id, ImageScan::sole()->website_id);
    }

    public function test_the_panel_removes_the_old_scans_of_versions_that_no_website_runs(): void
    {
        $image = $this->customImage();
        $website = $this->site($image);
        $kept = ImageScan::create(['image_id' => $image->id, 'digest' => self::DIGEST, 'trigger' => 'scheduled', 'state' => 'done', 'scanned_at' => now()]);
        $old = ImageScan::create(['image_id' => $image->id, 'digest' => self::BUILT, 'trigger' => 'scheduled', 'state' => 'done', 'scanned_at' => now()]);
        ImageScan::query()->update(['updated_at' => now()->subDays(ImageScans::KEEP_DAYS + 1), 'scanned_at' => now()->subDay()]);
        Carbon::setTestNow(now());

        $this->artisan('cloudfactory:image-scans')->expectsOutput('Started 0 image scans. Removed 1 old scans.')->assertSuccessful();
        $this->assertModelExists($kept);
        $this->assertModelMissing($old);
        Carbon::setTestNow();
        $this->assertSame($website->id, ImageScans::websiteFor($image)?->id);
    }

    public function test_only_an_administrator_changes_the_settings(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customer));
        $this->getJson('/api/v1/image-scans/settings')->assertForbidden();
        $this->putJson('/api/v1/image-scans/settings', ['enabled' => false])->assertForbidden();

        $this->actingWith($this->user());
        $this->getJson('/api/v1/image-scans/settings')->assertOk()->assertExactJson(['enabled' => true]);
        $this->putJson('/api/v1/image-scans/settings', ['enabled' => 'no'])->assertUnprocessable();
        $this->putJson('/api/v1/image-scans/settings', ['enabled' => false])->assertOk()->assertExactJson(['enabled' => false]);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Turned off image scans']);
        $this->getJson('/api/v1/image-scans/settings')->assertOk()->assertExactJson(['enabled' => false]);
    }
}
