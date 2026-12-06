<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Http\Controllers\Api\WebsiteController;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Image;
use App\Models\Server;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\ContainerImages;
use App\Services\ImageUpdateChecker;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use App\Services\Plugins\Outbound;
use App\Services\Registry\CosignVerifier;
use App\Services\Registry\RegistryClient;
use App\Services\RolloutEngine;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The container images of the customers (docs/container-images.md). */
class ContainerImageTest extends TestCase
{
    private const DIGEST_1 = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';

    private const DIGEST_2 = 'sha256:2222222222222222222222222222222222222222222222222222222222222222';

    private const DIGEST_3 = 'sha256:3333333333333333333333333333333333333333333333333333333333333333';

    /** The digest of the tag in the fake registry. */
    private string $digest = self::DIGEST_1;

    /** The addresses of the hosts in the fake DNS. */
    private array $addresses = ['ghcr.io' => ['140.82.112.33']];

    /** @var list<Request> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $addresses = &$this->addresses;
        $this->app->instance(Outbound::class, new class($addresses) extends Outbound
        {
            public function __construct(private array &$addresses) {}

            public function addresses(string $host): array
            {
                return $this->addresses[$host] ?? [];
            }
        });
        // A private registry: the token needs the sign-in of octocat.
        Http::fake(function (Request $request) {
            $this->sent[] = $request;
            $url = $request->url();
            if (str_starts_with($url, 'https://ghcr.io/token')) {
                return $request->hasHeader('Authorization', 'Basic '.base64_encode('octocat:ghp_secret-token'))
                    ? Http::response(['token' => 'pull-token'])
                    : Http::response(['errors' => [['code' => 'UNAUTHORIZED']]], 401);
            }
            if (str_starts_with($url, 'https://ghcr.io/v2/')) {
                return $request->hasHeader('Authorization', 'Bearer pull-token')
                    ? Http::response('', 200, ['Docker-Content-Digest' => $this->digest])
                    : Http::response('', 401, ['WWW-Authenticate' => 'Bearer realm="https://ghcr.io/token",service="ghcr.io"']);
            }

            return Http::response(['jobId' => 'x']);
        });
    }

    private function customerWithImages(bool $allowed = true): Customer
    {
        return $this->customer($this->plan(['features' => ['container_images' => $allowed]]));
    }

    private function webServer(): Server
    {
        return $this->server(['certificate_pem' => 'x', 'certificate_fingerprint' => str_repeat('a', 64)]);
    }

    private function addImage(array $fields = []): TestResponse
    {
        return $this->postJson('/api/v1/container-images', $fields + [
            'name' => 'Shop', 'reference' => 'ghcr.io/acme/shop', 'tag' => '1.4', 'containerPort' => 3000,
            'registryUsername' => 'octocat', 'registryPassword' => 'ghp_secret-token',
        ]);
    }

    public function test_a_customer_runs_a_website_from_an_image_of_its_own(): void
    {
        $customer = $this->customerWithImages();
        $server = $this->webServer();
        $this->actingWith($this->user(Role::Owner, $customer));

        $image = $this->addImage()->assertCreated()
            ->assertJsonPath('digest', self::DIGEST_1)->assertJsonPath('registryUsername', 'octocat')
            ->assertJsonPath('containerPort', 3000)->assertJsonPath('customerId', $customer->id)
            ->assertJsonMissingPath('registryPassword')->json();
        // The panel keeps the password encrypted.
        $raw = DB::table('images')->where('id', $image['id'])->value('registry_password');
        $this->assertStringNotContainsString('ghp_secret-token', $raw);
        $this->assertSame('ghp_secret-token', Image::find($image['id'])->registry_password);
        $this->assertStringNotContainsString('ghp_secret-token', $this->getJson('/api/v1/container-images')->assertOk()->assertJsonPath('canAdd', true)->getContent());

        $id = $this->postJson('/api/v1/websites', ['name' => 'shop.acme.example', 'imageId' => $image['id']])->assertAccepted()
            ->assertJsonPath('website.runtime.family', 'custom')->assertJsonPath('website.runtime.ownImage', true)
            ->assertJsonPath('website.runtime.digest', self::DIGEST_1)->json('job.id');
        $job = AgentJob::with('server')->findOrFail($id);
        $site = $job->payload['website'];
        $this->assertSame(['ghcr.io/acme/shop:1.4', self::DIGEST_1, 'custom', 3000], [$site['image'], $site['imageDigest'], $site['runtime'], $site['containerPort']]);
        $this->assertArrayHasKey('containerImage', $site);
        // The sign-in is not in the job. The panel adds it when it sends the job.
        $this->assertStringNotContainsString('ghp_secret-token', json_encode($job->payload));
        $this->assertSame($server->id, $job->server_id);
        app(AgentClient::class)->send($job);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/CreateWebsite')
            && $r->data()['website']['containerImage']->username === 'octocat'
            && $r->data()['website']['containerImage']->password === 'ghp_secret-token');
    }

    public function test_a_public_image_has_an_empty_object_for_the_agent(): void
    {
        $customer = $this->customerWithImages();
        $this->webServer();
        $this->actingWith($this->user());
        // A public image: the registry gives an anonymous token.
        $image = $this->addImage(['customerId' => $customer->id])->assertCreated()->json();
        Image::whereKey($image['id'])->update(['registry_username' => null, 'registry_password' => null]);

        $id = $this->postJson('/api/v1/websites', ['name' => 'shop.acme.example', 'imageId' => $image['id'], 'customerId' => $customer->id])->assertAccepted()->json('job.id');
        app(AgentClient::class)->send(AgentJob::with('server')->findOrFail($id));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/CreateWebsite')
            && str_contains($r->body(), '"containerImage":{}'));
    }

    public function test_the_plan_permits_the_images_of_the_customers(): void
    {
        // The switch is off by default.
        $this->actingWith($this->user());
        $switch = collect($this->getJson('/api/v1/plan-features')->assertOk()->json('data'))->firstWhere('key', 'container_images');
        $this->assertSame(['switch', false], [$switch['kind'], $switch['default']]);
        $this->assertFalse($this->plan()->allows('container_images'));

        $customer = $this->customerWithImages(false);
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->getJson('/api/v1/container-images')->assertOk()->assertJsonPath('canAdd', false);
        $this->addImage()->assertJsonValidationErrors(['plan' => 'The Business plan does not include own container images.']);
        $this->assertSame([], $this->sent);

        // An administrator can add an image for the customer, but the owner cannot use it.
        $this->webServer();
        $this->actingWith($this->user());
        $id = $this->addImage(['customerId' => $customer->id])->assertCreated()->json('id');
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->postJson('/api/v1/websites', ['name' => 'shop.acme.example', 'imageId' => $id])->assertJsonValidationErrors('plan');
        // The owner can change the name only. A new version of the image needs the switch.
        $this->patchJson("/api/v1/container-images/{$id}", ['name' => 'Shop app'])->assertOk();
        $this->sent = [];
        foreach ([['tag' => '1.5'], ['containerPort' => 8080], ['command' => ['node']], ['registryPassword' => 'ghp_secret-token']] as $change) {
            $this->patchJson("/api/v1/container-images/{$id}", $change)->assertJsonValidationErrors(['plan' => 'The Business plan does not include own container images.']);
        }
        $this->assertSame([], $this->sent);
    }

    public function test_only_the_websites_of_the_customer_use_its_image(): void
    {
        $acme = $this->customerWithImages();
        $other = $this->customerWithImages();
        $this->webServer();
        $this->actingWith($this->user(Role::Owner, $acme));
        $id = $this->addImage()->assertCreated()->json('id');

        $this->actingWith($this->user(Role::Owner, $other));
        $this->getJson('/api/v1/container-images')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/container-images/{$id}")->assertNotFound();
        $this->patchJson("/api/v1/container-images/{$id}", ['name' => 'Mine'])->assertNotFound();
        $this->deleteJson("/api/v1/container-images/{$id}")->assertNotFound();
        $this->postJson('/api/v1/websites', ['name' => 'other.example', 'imageId' => $id])->assertJsonValidationErrors('imageId');
        $official = $this->image();
        $website = $this->website($other, Server::first(), $this->image(['name' => 'Mine', 'family' => 'custom', 'custom' => true, 'reference' => 'ghcr.io/other/app', 'tag' => '1']), 'b.example');
        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $id])->assertJsonValidationErrors('imageId');

        // An administrator cannot use it for a different customer either.
        $this->actingWith($this->user());
        $this->postJson('/api/v1/websites', ['name' => 'other.example', 'imageId' => $id, 'customerId' => $other->id])
            ->assertJsonValidationErrors(['imageId' => 'Select an image of the customer of the website.']);
        // The image is not an image of the panel.
        $this->assertNotContains($id, array_column($this->getJson('/api/v1/images')->assertOk()->json('data'), 'id'));
        $this->assertNotContains($id, array_column($this->getJson('/api/v1/runtime-images')->assertOk()->json('data'), 'id'));
        $this->assertContains($official->id, array_column($this->getJson('/api/v1/runtime-images')->json('data'), 'id'));
    }

    public function test_the_panel_connects_only_to_a_public_address_of_the_registry(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customerWithImages()));
        $this->addresses['registry.internal.example'] = ['10.0.0.5'];
        $this->addresses['mixed.example'] = ['140.82.112.33', '::1'];

        $this->addImage(['reference' => 'registry.internal.example/acme/shop'])
            ->assertJsonValidationErrors(['reference' => 'The registry registry.internal.example does not have a public address. Use a registry on the internet.']);
        $this->addImage(['reference' => 'mixed.example/acme/shop'])->assertJsonValidationErrors('reference');
        $this->addImage(['reference' => 'localhost/acme/shop'])->assertJsonValidationErrors('reference');
        $this->addImage(['reference' => 'unknown.example/acme/shop'])->assertJsonValidationErrors('reference');
        $this->assertSame([], $this->sent);
    }

    public function test_a_wrong_sign_in_is_an_error_on_the_password(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customerWithImages()));

        $this->addImage(['registryPassword' => 'wrong'])
            ->assertJsonValidationErrors(['registryPassword' => 'The registry refused the sign-in. Check the user name and the password or the token.']);
        $this->addImage(['registryUsername' => null, 'registryPassword' => null])->assertJsonValidationErrors('registryPassword');
        $this->addImage(['registryUsername' => 'a:b'])->assertJsonValidationErrors('registryUsername');
        $this->addImage(['registryUsername' => 'octocat', 'registryPassword' => "a\nb"])->assertJsonValidationErrors('registryPassword');
    }

    public function test_a_new_digest_goes_to_each_website_and_a_failure_keeps_the_old_digest(): void
    {
        $customer = $this->customerWithImages();
        $server = $this->webServer();
        $this->actingWith($this->user(Role::Owner, $customer));
        $id = $this->addImage()->json('id');
        $image = Image::findOrFail($id);
        $one = $this->website($customer, $server, $image, 'one.example');
        $two = $this->website($customer, $server, $image, 'two.example');
        $failed = $this->website($customer, $server, $image, 'failed.example', ['status' => 'failed']);

        // A new name only: no registry, no job.
        $this->sent = [];
        $this->patchJson("/api/v1/container-images/{$id}", ['name' => 'Shop app'])->assertOk()->assertJsonPath('jobs', []);
        $this->assertSame([], $this->sent);
        // The same tag with no new digest: no job.
        $this->patchJson("/api/v1/container-images/{$id}", ['tag' => '1.4'])->assertOk()->assertJsonPath('jobs', []);

        // The tag has a new digest. Each website that the panel made gets it.
        $this->digest = self::DIGEST_2;
        $jobs = $this->patchJson("/api/v1/container-images/{$id}", ['tag' => '1.4'])->assertAccepted()
            ->assertJsonPath('image.digest', self::DIGEST_2)->assertJsonCount(2, 'jobs')->json('jobs');
        $this->assertSame([self::DIGEST_2, self::DIGEST_2, null], [$one->fresh()->image_pin['digest'], $two->fresh()->image_pin['digest'], $failed->fresh()->image_pin]);
        $job = AgentJob::findOrFail($jobs[0]['id']);
        $this->assertSame(AgentAction::SetRuntime, $job->action);
        $this->assertSame(self::DIGEST_2, $job->payload['website']['imageDigest']);
        $this->assertStringNotContainsString('ghp_secret-token', json_encode($job->payload));

        // The job of one website fails: it keeps the old digest, and the panel shows it.
        $website = Website::findOrFail($job->website_id);
        $this->jobFailed($job);
        $this->assertSame(self::DIGEST_1, $website->fresh()->image_pin['digest']);
        $this->getJson("/api/v1/websites/{$website->id}")->assertJsonPath('data.runtime.digest', self::DIGEST_1)->assertJsonPath('data.runtime.behind', true);
        $this->assertSame(self::DIGEST_1, JobDispatcher::websitePayload($website->fresh())['website']['imageDigest']);
        // A new website gets the new digest.
        $this->assertSame(self::DIGEST_2, $image->fresh()->digest);

        // Get the latest digest again: the registry has no new digest, but the website that
        // runs the old digest gets the current digest again. The other websites get no job.
        $retry = $this->patchJson("/api/v1/container-images/{$id}", ['tag' => '1.4'])->assertAccepted()->assertJsonCount(1, 'jobs')->json('jobs.0.id');
        $retry = AgentJob::findOrFail($retry);
        $this->assertSame([$website->id, self::DIGEST_2], [$retry->website_id, $retry->payload['website']['imageDigest']]);
        AgentJob::query()->update(['state' => 'succeeded']);
        $this->getJson("/api/v1/websites/{$website->id}")->assertJsonPath('data.runtime.behind', false);

        // A new port goes to the websites too. A failure keeps the old port with the old digest.
        $port = $this->patchJson("/api/v1/container-images/{$id}", ['containerPort' => 8080])->assertAccepted()->assertJsonCount(2, 'jobs')->json('jobs.0.id');
        $port = AgentJob::findOrFail($port);
        $this->assertSame(8080, $port->payload['website']['containerPort']);
        $this->jobFailed($port);
        $this->assertSame(3000, JobDispatcher::websitePayload(Website::findOrFail($port->website_id))['website']['containerPort']);
    }

    public function test_a_failed_job_does_not_undo_a_later_change_of_the_website(): void
    {
        $customer = $this->customerWithImages();
        $server = $this->webServer();
        $this->actingWith($this->user(Role::Owner, $customer));
        $id = $this->addImage()->json('id');
        $website = $this->website($customer, $server, Image::findOrFail($id), 'one.example');
        $pin = fn () => $website->fresh()->image_pin['digest'] ?? null;

        // Two updates of the image. The job of the first update fails after the second update.
        $this->digest = self::DIGEST_2;
        $first = AgentJob::findOrFail($this->patchJson("/api/v1/container-images/{$id}", ['tag' => '1.4'])->assertAccepted()->json('jobs.0.id'));
        $this->digest = self::DIGEST_3;
        $second = AgentJob::findOrFail($this->patchJson("/api/v1/container-images/{$id}", ['tag' => '1.4'])->assertAccepted()->json('jobs.0.id'));
        $this->jobFailed($first);
        $this->assertSame(self::DIGEST_3, $pin());
        // The second job fails too. The website never ran the second digest: it runs the first.
        $this->jobFailed($second->fresh());
        $this->assertSame(self::DIGEST_1, $pin());

        // A different change of the website does not put back an older version.
        $root = AgentJob::findOrFail($this->putJson("/api/v1/websites/{$website->id}/runtime", ['documentRoot' => 'web'])->assertAccepted()->json('job.id'));
        $this->digest = self::DIGEST_2;
        $this->patchJson("/api/v1/container-images/{$id}", ['tag' => '1.4'])->assertAccepted();
        $this->jobFailed($root);
        $this->assertSame(self::DIGEST_2, $pin());
        AgentJob::query()->update(['state' => 'succeeded']);

        // A different runtime while the job of an update is open.
        $other = $this->addImage(['name' => 'Other', 'reference' => 'ghcr.io/acme/other'])->assertCreated()->json('id');
        $this->digest = self::DIGEST_3;
        $update = AgentJob::findOrFail($this->patchJson("/api/v1/container-images/{$id}", ['tag' => '1.4'])->assertAccepted()->json('jobs.0.id'));
        $runtime = AgentJob::findOrFail($this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $other])->assertAccepted()->json('job.id'));
        $this->jobFailed($update);
        $this->assertSame([$other, null], [$website->fresh()->image_id, $website->fresh()->image_pin]);
        // The change of the runtime fails too: the website goes back to the version that it ran.
        $this->jobFailed($runtime->fresh());
        $this->assertSame([$id, self::DIGEST_2], [$website->fresh()->image_id, $pin()]);
    }

    public function test_a_small_change_of_the_start_command_goes_to_the_websites(): void
    {
        $customer = $this->customerWithImages();
        $server = $this->webServer();
        $this->actingWith($this->user(Role::Owner, $customer));
        $id = $this->addImage(['command' => ['app', '--workers', '01']])->assertCreated()->json('id');
        $this->website($customer, $server, Image::findOrFail($id), 'one.example');

        $job = $this->patchJson("/api/v1/container-images/{$id}", ['command' => ['app', '--workers', '1']])->assertAccepted()->assertJsonCount(1, 'jobs')->json('jobs.0.id');
        $this->assertSame(['app', '--workers', '1'], AgentJob::findOrFail($job)->payload['website']['command']);
    }

    public function test_a_website_that_the_panel_makes_again_gets_the_current_version(): void
    {
        $customer = $this->customerWithImages();
        $server = $this->webServer();
        $this->actingWith($this->user(Role::Owner, $customer));
        $image = Image::findOrFail($this->addImage()->json('id'));
        $website = $this->website($customer, $server, $image, 'one.example', ['status' => 'failed', 'image_pin' => ['digest' => self::DIGEST_2, 'containerPort' => 3000, 'command' => []]]);

        $job = WebsiteController::createAgain(app(JobDispatcher::class), $website);
        $this->assertNull($website->fresh()->image_pin);
        $this->assertSame(self::DIGEST_1, $job->payload['website']['imageDigest']);
    }

    public function test_the_sign_in_is_the_sign_in_of_the_image_in_the_job(): void
    {
        $customer = $this->customerWithImages();
        $server = $this->webServer();
        $this->actingWith($this->user(Role::Owner, $customer));
        $private = Image::findOrFail($this->addImage()->json('id'));
        $public = Image::findOrFail($this->addImage(['name' => 'Docs', 'reference' => 'ghcr.io/acme/docs'])->json('id'));
        $public->update(['registry_username' => null, 'registry_password' => null]);
        $website = $this->website($customer, $server, $private, 'shop.example');

        // The first job is for the public image. When the panel sends it, the website has the
        // private image again. The job does not get the sign-in of the private image.
        $toPublic = $this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $public->id])->assertAccepted()->json('job.id');
        $back = $this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $private->id])->assertAccepted()->json('job.id');
        app(AgentClient::class)->send(AgentJob::with('server')->findOrFail($toPublic));
        app(AgentClient::class)->send(AgentJob::with('server')->findOrFail($back));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/SetRuntime') && str_contains($r->body(), 'ghcr.io\/acme\/docs:1.4')
            && str_contains($r->body(), '"containerImage":{}'));
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/SetRuntime') && str_contains($r->body(), 'ghcr.io\/acme\/docs:1.4')
            && str_contains($r->body(), 'ghp_secret-token'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/SetRuntime') && str_contains($r->body(), 'ghcr.io\/acme\/shop:1.4')
            && ($r->data()['website']['containerImage']->password ?? null) === 'ghp_secret-token');

        // No sign-in for an image with a different reference, or of a different customer.
        $this->assertEquals((object) [], ContainerImages::withLogin($website, ['image' => 'evil.example/acme/shop:1.4', 'containerImage' => ['imageId' => $private->id]])['containerImage']);
        $stranger = $this->website($this->customerWithImages(), $server, $public, 'stranger.example');
        $this->assertEquals((object) [], ContainerImages::withLogin($stranger, ['image' => 'ghcr.io/acme/shop:1.4', 'containerImage' => ['imageId' => $private->id]])['containerImage']);
    }

    public function test_the_sign_in_changes_and_stays_secret(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customerWithImages()));
        $id = $this->addImage()->json('id');

        // A new password with the same user name. The panel checks it with the registry.
        $this->patchJson("/api/v1/container-images/{$id}", ['registryPassword' => 'wrong'])->assertJsonValidationErrors('registryPassword');
        $this->assertSame('ghp_secret-token', Image::find($id)->registry_password);
        // A new user name needs its password.
        $this->patchJson("/api/v1/container-images/{$id}", ['registryUsername' => 'robot'])->assertJsonValidationErrors('registryPassword');
        // No user name removes the sign-in. The private registry then refuses the image.
        $this->patchJson("/api/v1/container-images/{$id}", ['registryUsername' => null])
            ->assertJsonValidationErrors(['registryPassword' => 'The registry needs a sign-in for this image. Enter the user name and the password or the token.']);
        $this->assertSame('octocat', Image::find($id)->registry_username);
    }

    public function test_an_image_that_a_website_uses_cannot_be_removed(): void
    {
        $customer = $this->customerWithImages();
        $server = $this->webServer();
        $this->actingWith($this->user(Role::Owner, $customer));
        $id = $this->addImage()->json('id');
        $website = $this->website($customer, $server, Image::findOrFail($id), 'one.example');

        $this->deleteJson("/api/v1/container-images/{$id}")->assertStatus(409);
        // A change of the runtime that goes back to the image when it fails.
        $other = $this->addImage(['name' => 'Other', 'reference' => 'ghcr.io/acme/other'])->json('id');
        $job = $this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $other])->assertAccepted()->json('job.id');
        $this->assertSame($id, $website->fresh()->previous_image_id);
        $this->deleteJson("/api/v1/container-images/{$id}")->assertStatus(409)
            ->assertJsonPath('message', 'A change of the runtime of a website can still go back to this image. Wait until the job is complete.');
        AgentJob::whereKey($job)->update(['state' => 'succeeded']);
        $this->deleteJson("/api/v1/container-images/{$id}")->assertNoContent();
        $this->assertNull($website->fresh()->previous_image_id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Removed container image', 'target' => 'Shop']);
    }

    public function test_the_panel_does_not_look_for_new_versions_of_an_image_of_a_customer(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customerWithImages()));
        $image = Image::findOrFail($this->addImage()->json('id'));
        $checker = new ImageUpdateChecker(new RegistryClient, CosignVerifier::fromConfig(), app(RolloutEngine::class));

        $this->assertSame('no update: the customer updates the image', $checker->check($image));
    }

    public function test_the_installer_keeps_the_images_of_the_panel_apart_from_the_images_of_the_customers(): void
    {
        // A customer adds an official image of the panel as an image of its own.
        $reference = config('cloudfactory.registry').'/frankenphp-php8.4';
        $own = $this->image(['name' => 'Mine', 'family' => 'custom', 'custom' => true, 'reference' => $reference, 'tag' => '0.1.0',
            'customer_id' => $this->customerWithImages()->id, 'policy' => 'manual']);

        Artisan::call('cloudfactory:install', ['email' => 'admin@example.com', '--image-tag' => '0.1.9']);

        $this->assertSame(1, Image::where('reference', $reference)->whereNull('customer_id')->count());
        $this->assertSame(['0.1.0', null], [$own->fresh()->tag, $own->fresh()->available_tag]);
    }

    /** The agent reports that a job failed. */
    private function jobFailed(AgentJob $job): void
    {
        app(JobOutcome::class)->started($job);
        app(JobOutcome::class)->finish($job, JobState::Failed, 'the health check failed');
    }
}
