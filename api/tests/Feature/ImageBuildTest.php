<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\RolloutState;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Api\WebsiteController;
use App\Models\AgentJob;
use App\Models\Image;
use App\Models\Release;
use App\Models\Rollout;
use App\Models\Website;
use App\Services\ContainerImages;
use App\Services\Deploys\Deploys;
use App\Services\Deploys\ImageBuilds;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use App\Services\RolloutEngine;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The builds of an image from a Dockerfile in the Git repository of a website (docs/container-images.md). */
class ImageBuildTest extends TestCase
{
    private const DIGEST = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';

    private const BUILT_1 = 'sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const BUILT_2 = 'sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        Http::fake(['*' => Http::response(['jobId' => 'x'])]);
    }

    /** A website that runs a container image of its customer. */
    private function site(bool $allowed = true): Website
    {
        $customer = $this->customer($this->plan(['features' => ['container_images' => $allowed]]));
        $image = $this->image(['name' => 'Shop', 'family' => 'custom', 'php_version' => null, 'reference' => 'ghcr.io/acme/shop', 'tag' => '1.4',
            'digest' => self::DIGEST, 'container_port' => 3000, 'custom' => true, 'customer_id' => $customer->id]);

        return $this->website($customer, $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]), $image, 'shop.example');
    }

    /** The deploy settings of the website, with a Dockerfile build. */
    private function connect(Website $website, array $more = []): array
    {
        return $this->putJson("/api/v1/websites/{$website->id}/deploy", $more + ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main', 'buildMode' => 'dockerfile'])->assertOk()->json('source');
    }

    private function finish(AgentJob $job, JobState $state, array $result = [], ?string $error = null): void
    {
        app(JobOutcome::class)->started($job);
        app(JobOutcome::class)->finish($job, $state, $error, $result);
    }

    /** Starts a deploy, and the agent completes it with the image ID. */
    private function deploy(Website $website, ?string $imageId): array
    {
        $answer = $this->postJson("/api/v1/websites/{$website->id}/deploy/releases")->assertAccepted()->json();
        $job = AgentJob::findOrFail($answer['job']['id']);
        $this->finish($job, JobState::Succeeded, ['commit' => str_repeat('a', 40), 'imageId' => $imageId ?? '']);

        return [$answer['release']['id'], $job];
    }

    public function test_the_owner_selects_a_build_from_a_dockerfile(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->getJson("/api/v1/websites/{$website->id}/deploy")->assertOk()->assertJsonPath('canBuildImage', true);

        // The default is the build commands. The port is the port of the image of the website.
        $source = $this->connect($website, ['buildMode' => 'commands']);
        $this->assertSame(['commands', 'Dockerfile', '.', 3000], [$source['buildMode'], $source['dockerfile'], $source['buildContext'], $source['containerPort']]);

        $this->putJson("/api/v1/websites/{$website->id}/deploy", ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main',
            'buildMode' => 'docker', 'dockerfile' => '../Dockerfile', 'buildContext' => '/srv', 'containerPort' => 0])
            ->assertJsonValidationErrors(['buildMode', 'dockerfile', 'buildContext', 'containerPort']);

        $source = $this->connect($website, ['dockerfile' => 'docker/web.Dockerfile', 'buildContext' => 'web', 'containerPort' => 8000]);
        $this->assertSame(['dockerfile', 'docker/web.Dockerfile', 'web', 8000], [$source['buildMode'], $source['dockerfile'], $source['buildContext'], $source['containerPort']]);
    }

    public function test_only_a_website_that_runs_a_container_image_of_an_allowed_plan_builds_its_image(): void
    {
        // A website of a runtime of the panel.
        $customer = $this->customer($this->plan(['features' => ['container_images' => true]]));
        $php = $this->website($customer, $this->server(), $this->image());
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->getJson("/api/v1/websites/{$php->id}/deploy")->assertJsonPath('canBuildImage', false);
        $this->putJson("/api/v1/websites/{$php->id}/deploy", ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main', 'buildMode' => 'dockerfile'])
            ->assertJsonValidationErrors('buildMode');

        // A plan with no own container images.
        $website = $this->site(allowed: false);
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->getJson("/api/v1/websites/{$website->id}/deploy")->assertJsonPath('canBuildImage', false);
        $this->putJson("/api/v1/websites/{$website->id}/deploy", ['repository' => 'git@github.com:acme/shop.git', 'branch' => 'main', 'buildMode' => 'dockerfile'])
            ->assertJsonValidationErrors('plan');
        $this->connect($website, ['buildMode' => 'commands']);

        // The plan stops the switch after the owner selected the build: no deploy starts, also
        // not from the webhook or the branch check.
        $website->plan->update(['features' => ['container_images' => true]]);
        $this->connect($website);
        $website->plan->update(['features' => ['container_images' => false]]);
        $this->postJson("/api/v1/websites/{$website->id}/deploy/releases")->assertJsonValidationErrors('plan');
        $this->assertFalse(Deploys::allowed($website->fresh()));
        $this->assertSame(0, Release::count());
        // The owner can go back to the build commands.
        $this->connect($website, ['buildMode' => 'commands']);
        $this->assertTrue(Deploys::allowed($website->fresh()));
    }

    public function test_a_deploy_builds_the_image_of_its_release_and_the_website_runs_it(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->connect($website, ['dockerfile' => 'docker/web.Dockerfile', 'buildContext' => 'web', 'containerPort' => 8000, 'buildCommands' => ['make']]);

        $answer = $this->postJson("/api/v1/websites/{$website->id}/deploy/releases")->assertAccepted()->json();
        $id = $answer['release']['id'];
        $job = AgentJob::findOrFail($answer['job']['id']);
        $site = $job->payload['website'];
        // The job has the build and the name of the new image: no digest, no registry and no
        // build commands.
        $this->assertSame(['dockerfile' => 'docker/web.Dockerfile', 'context' => 'web'], $job->payload['imageBuild']);
        $this->assertSame(["localhost/cf-build:{$id}", '', 'custom', 8000, []], [$site['image'], $site['imageDigest'], $site['runtime'], $site['containerPort'], $site['command']]);
        $this->assertArrayNotHasKey('containerImage', $site);
        $this->assertSame([], $job->payload['buildCommands']);

        $this->finish($job, JobState::Succeeded, ['commit' => str_repeat('a', 40), 'imageId' => self::BUILT_1]);
        $this->assertSame(['id' => self::BUILT_1, 'containerPort' => 8000], Release::findOrFail($id)->built_image);
        $this->assertSame(['release' => $id, 'containerPort' => 8000], $website->fresh()->built_image);
        $this->assertSame(self::BUILT_1, collect($this->getJson("/api/v1/websites/{$website->id}/deploy")->json('releases'))->firstWhere('id', $id)['imageId']);
        $this->getJson("/api/v1/websites/{$website->id}")->assertJsonPath('data.runtime.builtRelease', $id)->assertJsonPath('data.runtime.behind', false);

        // The later jobs of the website have the built image.
        $later = JobDispatcher::websitePayload($website->fresh())['website'];
        $this->assertSame(["localhost/cf-build:{$id}", '', 8000], [$later['image'], $later['imageDigest'], $later['containerPort']]);
        $this->assertArrayNotHasKey('containerImage', $later);

        // A deploy with the build commands runs the own image of the website again.
        $this->connect($website, ['buildMode' => 'commands']);
        [$own, $job] = $this->deploy($website, null);
        $site = $job->payload['website'];
        $this->assertSame(['ghcr.io/acme/shop:1.4', self::DIGEST, 3000], [$site['image'], $site['imageDigest'], $site['containerPort']]);
        $this->assertArrayHasKey('containerImage', $site);
        $this->assertArrayNotHasKey('imageBuild', $job->payload);
        $this->assertSame(['make'], $job->payload['buildCommands']);
        $this->assertNull(Release::findOrFail($own)->built_image);
        $this->assertNull($website->fresh()->built_image);
        $this->getJson("/api/v1/websites/{$website->id}")->assertJsonPath('data.runtime.builtRelease', null);
    }

    public function test_the_website_goes_back_to_a_release_with_the_image_of_that_release(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->connect($website);
        [$first] = $this->deploy($website, self::BUILT_1);
        [$second] = $this->deploy($website, self::BUILT_2);
        $this->connect($website, ['buildMode' => 'commands']);
        [$own] = $this->deploy($website, null);

        $job = $this->postJson("/api/v1/websites/{$website->id}/deploy/releases/{$first}/activate")->assertAccepted()->json('job.id');
        $job = AgentJob::findOrFail($job);
        $this->assertSame(["localhost/cf-build:{$first}", ''], [$job->payload['website']['image'], $job->payload['website']['imageDigest']]);
        $this->finish($job, JobState::Succeeded);
        $this->assertSame(['release' => $first, 'containerPort' => 3000], $website->fresh()->built_image);

        // A release with no built image runs the own image of the website.
        $job = AgentJob::findOrFail($this->postJson("/api/v1/websites/{$website->id}/deploy/releases/{$own}/activate")->assertAccepted()->json('job.id'));
        $this->assertSame(['ghcr.io/acme/shop:1.4', self::DIGEST], [$job->payload['website']['image'], $job->payload['website']['imageDigest']]);
        $this->finish($job, JobState::Succeeded);
        $this->assertNull($website->fresh()->built_image);

        $job = AgentJob::findOrFail($this->postJson("/api/v1/websites/{$website->id}/deploy/releases/{$second}/activate")->assertAccepted()->json('job.id'));
        $this->assertSame("localhost/cf-build:{$second}", $job->payload['website']['image']);
    }

    public function test_a_failed_build_keeps_the_image_that_the_website_runs(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->connect($website);
        [$first] = $this->deploy($website, self::BUILT_1);

        $answer = $this->postJson("/api/v1/websites/{$website->id}/deploy/releases")->assertAccepted()->json();
        $job = AgentJob::findOrFail($answer['job']['id']);
        $job->update(['step' => 3]);
        $this->finish($job, JobState::Failed, [], 'the image build failed: exit status 1: COPY failed: no such file');
        // The owner sees the error of the build.
        $release = collect($this->getJson("/api/v1/websites/{$website->id}/deploy")->json('releases'))->firstWhere('id', $answer['release']['id']);
        $this->assertSame(['failed', null, 'the image build failed: exit status 1: COPY failed: no such file'], [$release['state'], $release['imageId'], $release['error']]);
        $this->assertSame(['release' => $first, 'containerPort' => 3000], $website->fresh()->built_image);

        // A result with no image or a bad ID gives no image.
        [$bad] = $this->deploy($website, 'sha256:xyz');
        $this->assertNull(Release::findOrFail($bad)->built_image);
    }

    public function test_a_new_image_of_the_website_stops_the_built_image(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->connect($website);
        [$first] = $this->deploy($website, self::BUILT_1);

        // An update of the own image does not go to a website that runs a built image. The
        // website gets the current version when it runs its own image again: no pin stays.
        $image = $website->image;
        $old = ContainerImages::version($image);
        $website->update(['image_pin' => $old]);
        $image->update(['digest' => 'sha256:'.str_repeat('2', 64)]);
        $this->assertSame([], ContainerImages::roll($image->fresh(), $old, app(JobDispatcher::class)));
        $this->assertNull($website->fresh()->image_pin);

        // A different image: the website runs that image. A failed job goes back to the built image.
        $other = Image::create(['name' => 'Shop 2', 'family' => 'custom', 'reference' => 'ghcr.io/acme/shop2', 'tag' => '1.0',
            'digest' => self::DIGEST, 'container_port' => 3000, 'custom' => true, 'customer_id' => $website->customer_id, 'signature_verified' => false]);
        $job = $this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $other->id])->assertAccepted()->json('job.id');
        $job = AgentJob::findOrFail($job);
        $this->assertSame('ghcr.io/acme/shop2:1.0', $job->payload['website']['image']);
        $this->assertNull($website->fresh()->built_image);
        $this->finish($job, JobState::Failed, [], 'the website did not start');
        $this->assertSame(['release' => $first, 'containerPort' => 3000], $website->fresh()->built_image);
    }

    public function test_an_update_of_the_own_image_keeps_the_version_of_a_go_back_to_the_own_image(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->connect($website);
        [$first] = $this->deploy($website, self::BUILT_1);
        $this->connect($website, ['buildMode' => 'commands']);
        [$own] = $this->deploy($website, null);
        $this->finish(AgentJob::findOrFail($this->postJson("/api/v1/websites/{$website->id}/deploy/releases/{$first}/activate")->assertAccepted()->json('job.id')), JobState::Succeeded);
        $image = $website->image;
        $old = ContainerImages::version($image);
        $image->update(['digest' => 'sha256:'.str_repeat('2', 64)]);
        $roll = fn () => ContainerImages::roll($image->fresh(), $old, app(JobDispatcher::class));

        // The website runs a built image, and goes back to a release with its own image. The go
        // back runs the old version, so the website keeps that version.
        $back = AgentJob::findOrFail($this->postJson("/api/v1/websites/{$website->id}/deploy/releases/{$own}/activate")->assertAccepted()->json('job.id'));
        $this->assertSame([], $roll());
        $this->assertSame($old, $website->fresh()->image_pin);
        // The go back fails, so the website still runs its built image. It gets the current
        // version when it runs its own image again.
        $this->finish($back, JobState::Failed, [], 'the website did not start');
        $this->assertNotNull($website->fresh()->built_image);
        $this->assertNull($website->fresh()->image_pin);
    }

    public function test_an_empty_port_is_the_port_of_the_image_that_the_website_has_now(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->assertSame(8000, $this->connect($website, ['containerPort' => 8000])['containerPort']);
        // A different setting keeps the port.
        $this->assertSame(8000, $this->connect($website, ['trigger' => 'webhook'])['containerPort']);
        // The image of the website has a different port now.
        $website->image->update(['container_port' => 5000]);
        $this->assertSame(5000, $this->connect($website, ['containerPort' => null])['containerPort']);
    }

    public function test_a_change_of_the_runtime_waits_for_a_deploy_that_builds_the_image(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->connect($website);
        $this->deploy($website, self::BUILT_1);
        $other = Image::create(['name' => 'Shop 2', 'family' => 'custom', 'reference' => 'ghcr.io/acme/shop2', 'tag' => '1.0',
            'digest' => self::DIGEST, 'container_port' => 3000, 'custom' => true, 'customer_id' => $website->customer_id, 'signature_verified' => false]);

        $answer = $this->postJson("/api/v1/websites/{$website->id}/deploy/releases")->assertAccepted()->json();
        // The job of the change would wait behind the deploy, with the image of the first release.
        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $other->id])->assertConflict();
        $this->patchJson("/api/v1/websites/{$website->id}/environment", ['variables' => ['APP_ENV' => 'production']])->assertConflict();
        // An update of the own image keeps the version that the website has.
        $image = $website->image;
        $old = ContainerImages::version($image);
        $website->update(['built_image' => null]);
        $image->update(['digest' => 'sha256:'.str_repeat('2', 64)]);
        $this->assertSame([], ContainerImages::roll($image->fresh(), $old, app(JobDispatcher::class)));
        $this->assertSame(self::DIGEST, $website->fresh()->image_pin['digest']);

        $this->finish(AgentJob::findOrFail($answer['job']['id']), JobState::Succeeded, ['commit' => str_repeat('b', 40), 'imageId' => self::BUILT_2]);
        $this->assertSame($answer['release']['id'], $website->fresh()->built_image['release']);
        // The website gets the current version of its own image when it runs that image again.
        $this->assertNull($website->fresh()->image_pin);
        $this->patchJson("/api/v1/websites/{$website->id}/environment", ['variables' => ['APP_ENV' => 'production']])->assertAccepted();

        // A deploy with the build commands of a website that runs its own image does not stop a change.
        $this->connect($website, ['buildMode' => 'commands']);
        $this->deploy($website, null);
        $this->postJson("/api/v1/websites/{$website->id}/deploy/releases")->assertAccepted();
        $this->patchJson("/api/v1/websites/{$website->id}/environment", ['variables' => ['APP_ENV' => 'staging']])->assertAccepted();
    }

    public function test_a_change_of_the_runtime_waits_for_the_image_of_the_job_not_for_the_settings(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->connect($website);
        [$first] = $this->deploy($website, self::BUILT_1);
        $this->connect($website, ['buildMode' => 'commands']);
        [$own] = $this->deploy($website, null);
        $environment = fn () => $this->patchJson("/api/v1/websites/{$website->id}/environment", ['variables' => ['APP_ENV' => 'production']]);

        // A go back to a release with a built image, while the settings have the build commands.
        $job = AgentJob::findOrFail($this->postJson("/api/v1/websites/{$website->id}/deploy/releases/{$first}/activate")->assertAccepted()->json('job.id'));
        $environment()->assertConflict();
        $this->finish($job, JobState::Succeeded);
        $job = AgentJob::findOrFail($this->postJson("/api/v1/websites/{$website->id}/deploy/releases/{$own}/activate")->assertAccepted()->json('job.id'));
        $this->finish($job, JobState::Succeeded);
        $this->assertNull($website->fresh()->built_image);

        // A deploy that builds the image, while the owner changes the settings to build commands.
        $this->connect($website, ['buildMode' => 'dockerfile']);
        $answer = $this->postJson("/api/v1/websites/{$website->id}/deploy/releases")->assertAccepted()->json();
        $this->connect($website, ['buildMode' => 'commands']);
        $environment()->assertConflict();
        $this->finish(AgentJob::findOrFail($answer['job']['id']), JobState::Succeeded, ['commit' => str_repeat('b', 40), 'imageId' => self::BUILT_2]);
        $environment()->assertAccepted();
    }

    public function test_a_roll_back_waits_for_a_deploy_that_builds_the_image(): void
    {
        $customer = $this->customer($this->plan(['features' => ['container_images' => true]]));
        $image = $this->image(['name' => 'Storefront', 'family' => 'custom', 'php_version' => null, 'reference' => 'registry.example/acme/storefront', 'tag' => '1.0',
            'digest' => self::DIGEST, 'container_port' => 8080, 'custom' => true, 'available_tag' => '2.0', 'available_digest' => 'sha256:'.str_repeat('3', 64)]);
        $server = $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]);
        [$failing, $building] = array_map(fn ($name) => $this->website($customer, $server, $image, $name), ['failing.example', 'building.example']);
        $this->actingWith($this->user(Role::Owner, $customer));
        // Both websites run the new tag of the rollout, and each one starts a deploy that builds its image.
        $rollout = Rollout::create(['image_id' => $image->id, 'from_tag' => '1.0', 'to_tag' => '2.0', 'state' => RolloutState::Running, 'stage' => 1,
            'website_ids' => [$failing->id, $building->id], 'updated_ids' => [$failing->id, $building->id], 'rolled_back' => []]);
        $deploys = [];
        foreach ([$failing, $building] as $website) {
            $website->update(['image_tag' => '2.0']);
            $this->connect($website);
            $deploys[] = AgentJob::findOrFail($this->postJson("/api/v1/websites/{$website->id}/deploy/releases")->assertAccepted()->json('job.id'));
        }

        app(RolloutEngine::class)->rollBack($rollout);
        // The job of the roll back would wait behind the deploy, with the image of before the deploy.
        $this->assertSame(0, AgentJob::where('action', AgentAction::SetRuntime)->count());
        $this->assertSame(['1.0', '1.0'], [$failing->fresh()->image_tag, $building->fresh()->image_tag]);

        // The build fails: the website runs its own image, and gets the old tag now.
        $this->finish($deploys[0], JobState::Failed, [], 'the image build failed');
        $job = AgentJob::where('action', AgentAction::SetRuntime)->where('website_id', $failing->id)->sole();
        $this->assertSame(['registry.example/acme/storefront:1.0', 'Roll back Storefront to 1.0'], [$job->payload['website']['image'], $job->title]);
        // The build succeeds: the website runs its built image, and gets the old tag when it
        // runs its own image again.
        $this->finish($deploys[1], JobState::Succeeded, ['commit' => str_repeat('a', 40), 'imageId' => self::BUILT_1]);
        $this->assertSame(0, AgentJob::where('action', AgentAction::SetRuntime)->where('website_id', $building->id)->count());
        $this->assertNull($building->fresh()->image_tag);
    }

    public function test_an_image_rollout_skips_the_websites_that_run_or_build_their_own_image(): void
    {
        // A custom image of an administrator, with a new tag.
        $customer = $this->customer($this->plan(['features' => ['container_images' => true]]));
        $image = $this->image(['name' => 'Storefront', 'family' => 'custom', 'php_version' => null, 'reference' => 'registry.example/acme/storefront', 'tag' => '1.0',
            'digest' => self::DIGEST, 'container_port' => 8080, 'custom' => true, 'available_tag' => '2.0', 'available_digest' => 'sha256:'.str_repeat('3', 64)]);
        $server = $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]);
        [$built, $plain, $building, $leaving, $rebuilding, $failing] = array_map(fn ($name) => $this->website($customer, $server, $image, $name),
            ['built.example', 'plain.example', 'building.example', 'leaving.example', 'rebuilding.example', 'failing.example']);
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->connect($built);
        $this->deploy($built, self::BUILT_1);
        $this->connect($building);
        $this->postJson("/api/v1/websites/{$building->id}/deploy/releases")->assertAccepted();
        // A website that runs a built image, and whose deploy with build commands runs the old tag.
        $this->connect($leaving);
        $this->deploy($leaving, self::BUILT_2);
        $this->connect($leaving, ['buildMode' => 'commands']);
        $this->postJson("/api/v1/websites/{$leaving->id}/deploy/releases")->assertAccepted();
        // A website that runs a built image, and whose deploy builds a new image.
        $this->connect($rebuilding);
        $this->deploy($rebuilding, self::BUILT_1);
        $this->postJson("/api/v1/websites/{$rebuilding->id}/deploy/releases")->assertAccepted();
        // A website like the leaving website, whose deploy will fail.
        $this->connect($failing);
        $this->deploy($failing, self::BUILT_2);
        $this->connect($failing, ['buildMode' => 'commands']);
        $failed = AgentJob::findOrFail($this->postJson("/api/v1/websites/{$failing->id}/deploy/releases")->assertAccepted()->json('job.id'));

        $rollout = app(RolloutEngine::class)->start($image->fresh());
        $this->assertEqualsCanonicalizing([$plain->id, $building->id], $rollout->website_ids);
        foreach (range(1, 4) as $stage) {
            foreach (AgentJob::where('rollout_id', $rollout->id)->where('state', 'queued')->get() as $job) {
                app(JobOutcome::class)->finish($job, JobState::Succeeded);
            }
        }
        // Only the website that runs the image got the new tag.
        $this->assertSame([$plain->id], AgentJob::where('rollout_id', $rollout->id)->pluck('website_id')->all());
        $this->assertSame('done', $rollout->fresh()->state->value);
        // The website that builds its image keeps the old tag, and so does the website whose
        // deploy runs the old tag. The website that runs a built image gets the new tag when it
        // runs its own image again.
        $this->assertSame([null, null, '1.0', '1.0'], [$built->fresh()->image_tag, $plain->fresh()->image_tag, $building->fresh()->image_tag, $leaving->fresh()->image_tag]);
        // They also keep the old digest, so that their next job does not run the new version.
        $this->assertSame([null, null, self::DIGEST, self::DIGEST], [$built->fresh()->image_pin, $plain->fresh()->image_pin, $building->fresh()->image_pin['digest'], $leaving->fresh()->image_pin['digest']]);
        $this->assertSame(['registry.example/acme/storefront:1.0', self::DIGEST], array_values(array_intersect_key(JobDispatcher::websitePayload($leaving->fresh(), built: false)['website'], ['image' => 1, 'imageDigest' => 1])));
        // A website whose deploy runs a built image follows the image: it runs a built image
        // after the deploy, also when the deploy fails.
        $this->assertSame([null, null], [$rebuilding->fresh()->image_tag, $rebuilding->fresh()->image_pin]);
        // A deploy that runs the old tag fails, and the website still runs its built image. It
        // gets the new version when it runs its own image again.
        $this->assertSame(self::DIGEST, $failing->fresh()->image_pin['digest']);
        $this->finish($failed, JobState::Failed, [], 'the health check failed');
        $this->assertSame([null, null], [$failing->fresh()->image_tag, $failing->fresh()->image_pin]);
        $this->assertSame(['registry.example/acme/storefront:2.0', 'sha256:'.str_repeat('3', 64)], array_values(array_intersect_key(JobDispatcher::websitePayload($failing->fresh(), built: false)['website'], ['image' => 1, 'imageDigest' => 1])));
    }

    public function test_the_new_version_after_an_update_waits_for_a_deploy_that_started_during_the_update(): void
    {
        $customer = $this->customer($this->plan(['features' => ['container_images' => true]]));
        $image = $this->image(['name' => 'Storefront', 'family' => 'custom', 'php_version' => null, 'reference' => 'registry.example/acme/storefront', 'tag' => '1.0',
            'digest' => self::DIGEST, 'container_port' => 8080, 'custom' => true, 'available_tag' => '2.0', 'available_digest' => 'sha256:'.str_repeat('3', 64)]);
        $server = $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]);
        $website = $this->website($customer, $server, $image, 'shop.example');
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->connect($website, ['buildMode' => 'commands']);
        $this->deploy($website, null);
        $rollout = app(RolloutEngine::class)->start($image->fresh());
        $update = AgentJob::where('rollout_id', $rollout->id)->sole();

        // A deploy starts while the update runs. It has the version of before the update.
        $answer = $this->postJson("/api/v1/websites/{$website->id}/deploy/releases")->assertAccepted()->json();
        $deploy = AgentJob::findOrFail($answer['job']['id']);
        $this->assertSame(['registry.example/acme/storefront:1.0', self::DIGEST], [$deploy->payload['website']['image'], $deploy->payload['website']['imageDigest']]);
        $this->finish($update, JobState::Succeeded);
        // The new version goes to the server when the deploy is complete, not before it: a job
        // now would have the release of before the deploy.
        $this->assertSame(0, AgentJob::where('website_id', $website->id)->where('action', AgentAction::SetRuntime)->whereNull('rollout_id')->count());

        $this->finish($deploy, JobState::Succeeded, ['commit' => str_repeat('b', 40), 'imageId' => '']);
        $again = AgentJob::where('website_id', $website->id)->where('action', AgentAction::SetRuntime)->whereNull('rollout_id')->sole();
        $this->assertSame(['registry.example/acme/storefront:2.0', 'sha256:'.str_repeat('3', 64)], [$again->payload['website']['image'], $again->payload['website']['imageDigest']]);
        $this->assertSame($website->fresh()->document_root, $again->payload['website']['documentRoot']);
        $this->assertStringContainsString($answer['release']['id'], $again->payload['website']['documentRoot']);
        // When the new version fails, the agent keeps the container of the deploy.
        $this->assertTrue($again->payload[RolloutEngine::FROM_CONTAINER]);
        $this->finish($again, JobState::Failed, [], 'the health check failed');
        $this->assertSame(['1.0', ['digest' => self::DIGEST]], [$website->fresh()->image_tag, $website->fresh()->image_pin]);
    }

    public function test_a_failed_new_version_keeps_the_version_of_a_change_during_the_deploy(): void
    {
        $customer = $this->customer($this->plan(['features' => ['container_images' => true]]));
        $image = $this->image(['name' => 'Storefront', 'family' => 'custom', 'php_version' => null, 'reference' => 'registry.example/acme/storefront', 'tag' => '1.0',
            'digest' => self::DIGEST, 'container_port' => 8080, 'custom' => true, 'available_tag' => '2.0', 'available_digest' => 'sha256:'.str_repeat('3', 64)]);
        $server = $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]);
        $website = $this->website($customer, $server, $image, 'shop.example');
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->connect($website, ['buildMode' => 'commands']);
        $this->deploy($website, null);
        $rollout = app(RolloutEngine::class)->start($image->fresh());
        $update = AgentJob::where('rollout_id', $rollout->id)->sole();
        $answer = $this->postJson("/api/v1/websites/{$website->id}/deploy/releases")->assertAccepted()->json();
        $this->finish($update, JobState::Succeeded);
        // A change of the environment variables while the deploy runs has the new version.
        $change = AgentJob::findOrFail($this->patchJson("/api/v1/websites/{$website->id}/environment", ['variables' => ['APP_ENV' => 'production']])->assertAccepted()->json('job.id'));
        $this->assertSame(['registry.example/acme/storefront:2.0', 'sha256:'.str_repeat('3', 64)], [$change->payload['website']['image'], $change->payload['website']['imageDigest']]);

        $this->finish(AgentJob::findOrFail($answer['job']['id']), JobState::Succeeded, ['commit' => str_repeat('b', 40), 'imageId' => '']);
        $again = AgentJob::where('website_id', $website->id)->where('action', AgentAction::SetRuntime)->whereNull('rollout_id')->whereKeyNot($change->id)->sole();
        $this->finish($change, JobState::Succeeded);
        // The new version fails after the change, so the agent keeps the container of the change.
        $this->finish($again, JobState::Failed, [], 'the health check failed');
        $this->assertSame(['registry.example/acme/storefront:2.0', 'sha256:'.str_repeat('3', 64)], array_values(array_intersect_key(JobDispatcher::websitePayload($website->fresh())['website'], ['image' => 1, 'imageDigest' => 1])));
    }

    public function test_a_failed_job_during_the_update_ignores_a_deploy_that_builds_the_image(): void
    {
        $customer = $this->customer($this->plan(['features' => ['container_images' => true]]));
        $image = $this->image(['name' => 'Storefront', 'family' => 'custom', 'php_version' => null, 'reference' => 'registry.example/acme/storefront', 'tag' => '1.0',
            'digest' => self::DIGEST, 'container_port' => 8080, 'custom' => true, 'available_tag' => '2.0', 'available_digest' => 'sha256:'.str_repeat('3', 64)]);
        $server = $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]);
        $website = $this->website($customer, $server, $image, 'shop.example');
        $website->forceFill(['created_at' => now()->subHour()])->save();
        $this->website($customer, $server, $image, 'other.example');
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->connect($website, ['buildMode' => 'dockerfile']);
        $rollout = app(RolloutEngine::class)->start($image->fresh());
        // A change with the old version while the update runs.
        $change = app(JobDispatcher::class)->dispatch($server, AgentAction::SetRuntime, JobDispatcher::websitePayload($website->fresh()) + ['previousImageId' => $image->id, 'previousTag' => '1.0'], 'Apply the memory limit', $website);
        $this->finish(AgentJob::where('rollout_id', $rollout->id)->where('website_id', $website->id)->sole(), JobState::Succeeded);
        // A deploy that builds the image starts after the update.
        $deploy = $this->postJson("/api/v1/websites/{$website->id}/deploy/releases")->assertAccepted()->json('job.id');
        $this->assertStringStartsWith(ImageBuilds::REPOSITORY.':', AgentJob::findOrFail($deploy)->payload['website']['image']);

        // The change fails, so the agent keeps the container of the update.
        $this->finish($change, JobState::Failed, [], 'the health check failed');
        $this->assertSame(['2.0', ['digest' => 'sha256:'.str_repeat('3', 64)]], [$website->fresh()->image_tag, $website->fresh()->image_pin]);
    }

    public function test_an_update_and_its_roll_back_wait_for_a_deploy_with_build_commands(): void
    {
        $customer = $this->customer($this->plan(['features' => ['container_images' => true]]));
        $image = $this->image(['name' => 'Storefront', 'family' => 'custom', 'php_version' => null, 'reference' => 'registry.example/acme/storefront', 'tag' => '1.0',
            'digest' => self::DIGEST, 'container_port' => 8080, 'custom' => true, 'available_tag' => '2.0', 'available_digest' => 'sha256:'.str_repeat('3', 64)]);
        $server = $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]);
        [$deploying, $canary] = array_map(fn ($name) => $this->website($customer, $server, $image, $name), ['deploying.example', 'canary.example']);
        // The website with the deploy is the first website of the image, so it would be the canary.
        $deploying->forceFill(['created_at' => now()->subHour()])->save();
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->connect($deploying, ['buildMode' => 'commands']);
        $this->deploy($deploying, null);
        $first = $this->postJson("/api/v1/websites/{$deploying->id}/deploy/releases")->assertAccepted()->json();

        // The update would wait behind the deploy, with the release of before the deploy.
        $rollout = app(RolloutEngine::class)->start($image->fresh());
        $this->assertSame([$canary->id], AgentJob::where('rollout_id', $rollout->id)->pluck('website_id')->all());
        $this->finish(AgentJob::findOrFail($first['job']['id']), JobState::Succeeded, ['commit' => str_repeat('b', 40), 'imageId' => '']);

        // The deploy is complete, so the next stage updates the website. A second deploy
        // starts while that update runs, and the administrator rolls back.
        $this->finish(AgentJob::where('rollout_id', $rollout->id)->where('website_id', $canary->id)->sole(), JobState::Succeeded);
        $update = AgentJob::where('rollout_id', $rollout->id)->where('website_id', $deploying->id)->sole();
        app(JobOutcome::class)->started($update);
        $second = $this->postJson("/api/v1/websites/{$deploying->id}/deploy/releases")->assertAccepted()->json();
        app(RolloutEngine::class)->rollBack($rollout->fresh());
        $this->finish($update, JobState::Succeeded);
        // The job of the roll back waits for the deploy, and then has its release.
        $this->assertSame(0, AgentJob::where('website_id', $deploying->id)->where('title', 'Roll back Storefront to 1.0')->count());
        $this->finish(AgentJob::findOrFail($second['job']['id']), JobState::Succeeded, ['commit' => str_repeat('c', 40), 'imageId' => '']);
        $back = AgentJob::where('website_id', $deploying->id)->where('title', 'Roll back Storefront to 1.0')->sole();
        $this->assertSame(['registry.example/acme/storefront:1.0', self::DIGEST], [$back->payload['website']['image'], $back->payload['website']['imageDigest']]);
        $this->assertStringContainsString($second['release']['id'], $back->payload['website']['documentRoot']);
    }

    public function test_a_failed_job_before_a_roll_back_that_waits_for_a_deploy_keeps_the_roll_back(): void
    {
        $customer = $this->customer($this->plan(['features' => ['container_images' => true]]));
        $image = $this->image(['name' => 'Storefront', 'family' => 'custom', 'php_version' => null, 'reference' => 'registry.example/acme/storefront', 'tag' => '1.0',
            'digest' => self::DIGEST, 'container_port' => 8080, 'custom' => true, 'available_tag' => '2.0', 'available_digest' => 'sha256:'.str_repeat('3', 64)]);
        $server = $this->server(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]);
        $website = $this->website($customer, $server, $image, 'shop.example');
        $website->forceFill(['created_at' => now()->subHour()])->save();
        // A second website, so that the rollout does not end at the canary.
        $this->website($customer, $server, $image, 'other.example');
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->connect($website, ['buildMode' => 'commands']);
        $this->deploy($website, null);
        $rollout = app(RolloutEngine::class)->start($image->fresh());
        $this->finish(AgentJob::where('rollout_id', $rollout->id)->sole(), JobState::Succeeded);
        // A change with the new version, then a deploy. The roll back waits for the deploy.
        $website->refresh();
        $change = app(JobDispatcher::class)->dispatch($server, AgentAction::SetRuntime, JobDispatcher::websitePayload($website) + ['previousImageId' => $website->image_id, 'previousTag' => $website->currentTag()], 'Apply the memory limit', $website);
        $answer = $this->postJson("/api/v1/websites/{$website->id}/deploy/releases")->assertAccepted()->json();
        app(RolloutEngine::class)->rollBack($rollout->fresh());

        // The change fails before the deploy ends. The roll back still gets the old version.
        $this->finish($change, JobState::Failed, [], 'the health check failed');
        $this->finish(AgentJob::findOrFail($answer['job']['id']), JobState::Succeeded, ['commit' => str_repeat('b', 40), 'imageId' => '']);
        $back = AgentJob::where('website_id', $website->id)->where('title', 'Roll back Storefront to 1.0')->sole();
        $this->assertSame(['registry.example/acme/storefront:1.0', self::DIGEST], [$back->payload['website']['image'], $back->payload['website']['imageDigest']]);
    }

    public function test_a_move_keeps_only_the_built_image_that_the_website_runs(): void
    {
        $website = $this->site();
        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->connect($website);
        [$first] = $this->deploy($website, self::BUILT_1);
        $this->connect($website, ['buildMode' => 'commands']);
        [$own] = $this->deploy($website, null);
        $this->connect($website, ['buildMode' => 'dockerfile']);
        [$live] = $this->deploy($website, self::BUILT_2);

        $new = $this->server(['name' => 'web-2', 'certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('cd', 32)]);
        $website->update(['status' => WebsiteStatus::Moving, 'moving_to_server_id' => $new->id]);
        $job = app(JobDispatcher::class)->dispatch($new, AgentAction::ReceiveWebsite, ['website' => JobDispatcher::websitePayload($website->fresh())['website'], 'stopped' => false], 'Receive', $website);
        $this->finish($job, JobState::Succeeded);

        $this->assertSame($new->id, $website->fresh()->server_id);
        $states = Release::whereIn('id', [$first, $own, $live])->pluck('state', 'id');
        $this->assertSame([Release::REMOVED, Release::READY, Release::READY], [$states[$first], $states[$own], $states[$live]]);
        $this->postJson("/api/v1/websites/{$website->id}/deploy/releases/{$first}/activate")->assertStatus(422);

        // The website runs a different image, and its live release keeps its built image. The
        // move does not send that image, so the release cannot go live again.
        $other = Image::create(['name' => 'Shop 2', 'family' => 'custom', 'reference' => 'ghcr.io/acme/shop2', 'tag' => '1.0',
            'digest' => self::DIGEST, 'container_port' => 3000, 'custom' => true, 'customer_id' => $website->customer_id, 'signature_verified' => false]);
        $this->finish(AgentJob::findOrFail($this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $other->id])->assertAccepted()->json('job.id')), JobState::Succeeded);
        $third = $this->server(['name' => 'web-3', 'certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ef', 32)]);
        $website->refresh()->update(['status' => WebsiteStatus::Moving, 'moving_to_server_id' => $third->id]);
        $job = app(JobDispatcher::class)->dispatch($third, AgentAction::ReceiveWebsite, ['website' => JobDispatcher::websitePayload($website->fresh())['website'], 'stopped' => false], 'Receive', $website);
        $this->finish($job, JobState::Succeeded);
        $this->assertSame($third->id, $website->fresh()->server_id);
        $this->assertSame(Release::REMOVED, Release::findOrFail($live)->state);
        $this->assertTrue(Release::findOrFail($live)->live);
    }

    public function test_a_copy_of_the_website_runs_its_own_image_until_a_deploy_builds_one(): void
    {
        $website = $this->site();
        $website->update(['status' => 'failed', 'built_image' => ['release' => '01jbuilt', 'containerPort' => 3000]]);
        $job = WebsiteController::createAgain(app(JobDispatcher::class), $website->fresh());
        $this->assertSame(AgentAction::CreateWebsite, $job->action);
        $this->assertSame('ghcr.io/acme/shop:1.4', $job->payload['website']['image']);
        $this->assertNull($website->fresh()->built_image);
    }
}
