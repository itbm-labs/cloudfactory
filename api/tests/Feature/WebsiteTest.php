<?php

namespace Tests\Feature;

use App\Enums\DomainKind;
use App\Enums\Role;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\Website;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WebsiteTest extends TestCase
{
    public function test_creating_a_website_queues_a_job_for_the_agent(): void
    {
        $customer = $this->customer();
        $server = $this->server();
        $image = $this->image();
        $this->actingWith($this->user(Role::Owner, $customer));

        $response = $this->postJson('/api/v1/websites', ['name' => 'acme.example', 'imageId' => $image->id, 'planId' => $customer->plan_id])
            ->assertAccepted()
            ->assertJsonPath('website.name', 'acme.example')
            ->assertJsonPath('website.status', 'starting')
            ->assertJsonPath('job.state', 'queued');

        $job = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame($server->id, $job->server_id);
        // CF-03: the edge proxy does not serve the domain until the owner verifies it.
        $this->assertSame([], $job->payload['website']['domains']);
        $response->assertJsonPath('website.domains.0.verified', false)
            ->assertJsonPath('website.domains.0.verification.name', '_cloudfactory-challenge.acme.example');
        Queue::assertPushed(SendJobToAgent::class, fn ($q) => $q->jobId === $job->id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Created website', 'target' => 'acme.example']);
    }

    public function test_a_customer_selects_an_official_image_and_no_server(): void
    {
        $customer = $this->customer();
        $server = $this->server();
        $official = $this->image();
        $custom = $this->image(['name' => 'Mine', 'reference' => 'ghcr.io/me/app', 'family' => 'custom', 'custom' => true]);
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->getJson('/api/v1/runtime-images')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $official->id);
        $this->postJson('/api/v1/websites', ['name' => 'a.example', 'imageId' => $custom->id, 'planId' => $customer->plan_id])
            ->assertUnprocessable()->assertJsonValidationErrors('imageId');
        $this->postJson('/api/v1/websites', ['name' => 'a.example', 'imageId' => $official->id, 'planId' => $customer->plan_id, 'serverId' => $server->id])
            ->assertUnprocessable()->assertJsonValidationErrors('serverId');
    }

    public function test_the_website_name_must_be_a_domain_that_is_not_in_use(): void
    {
        $customer = $this->customer();
        $server = $this->server();
        $image = $this->image();
        $this->website($customer, $server, $image, 'acme.example');
        $this->actingWith($this->user(Role::Owner, $customer));

        foreach (['acme.example', 'Not a domain', 'nodot', '-bad.example'] as $name) {
            $this->postJson('/api/v1/websites', ['name' => $name, 'imageId' => $image->id, 'planId' => $customer->plan_id])
                ->assertJsonValidationErrors('name');
        }
    }

    public function test_the_plan_limits_the_number_of_websites(): void
    {
        $customer = $this->customer($this->plan(['name' => 'Starter', 'websites' => 1]));
        $server = $this->server();
        $image = $this->image();
        $this->website($customer, $server, $image, 'one.example');
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->postJson('/api/v1/websites', ['name' => 'two.example', 'imageId' => $image->id, 'planId' => $customer->plan_id])
            ->assertJsonValidationErrors(['name' => 'The Starter plan allows 1 websites.']);
    }

    public function test_an_owner_sees_only_their_websites(): void
    {
        $plan = $this->plan();
        $mine = $this->customer($plan);
        $other = $this->customer($plan, ['name' => 'Other']);
        $server = $this->server();
        $image = $this->image();
        $this->website($mine, $server, $image, 'mine.example');
        $theirs = $this->website($other, $server, $image, 'theirs.example');
        $this->actingWith($this->user(Role::Owner, $mine));

        $this->getJson('/api/v1/websites')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'mine.example');
        $this->getJson("/api/v1/websites/{$theirs->id}")->assertNotFound();
    }

    public function test_a_reseller_sees_the_websites_of_their_customers(): void
    {
        $plan = $this->plan();
        $reseller = $this->customer($plan, ['name' => 'Agency', 'role' => 'reseller']);
        $client = $this->customer($plan, ['name' => 'Bakery', 'reseller_id' => $reseller->id]);
        $stranger = $this->customer($plan, ['name' => 'Stranger']);
        $server = $this->server();
        $image = $this->image();
        $this->website($client, $server, $image, 'bakery.example');
        $this->website($stranger, $server, $image, 'stranger.example');
        $this->actingWith($this->user(Role::Reseller, $reseller));

        $this->getJson('/api/v1/websites')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'bakery.example');
    }

    public function test_only_administrators_set_limits_directly(): void
    {
        $customer = $this->customer();
        $website = $this->website($customer, $this->server(), $this->image());
        $limits = ['vcpus' => 4, 'memoryBytes' => 1, 'diskBytes' => 1, 'diskIoBytesPerSecond' => 1, 'processes' => 10];

        $this->actingWith($this->user(Role::Owner, $customer));
        $this->patchJson("/api/v1/websites/{$website->id}", ['limits' => $limits])->assertForbidden();

        $this->actingWith($this->user());
        $this->patchJson("/api/v1/websites/{$website->id}", ['limits' => $limits])->assertOk()->assertJsonPath('job.action', 'SetLimits');
    }

    public function test_a_website_shows_the_limits_that_its_server_does_not_apply_and_its_bandwidth_block(): void
    {
        $customer = $this->customer();
        $server = $this->server();
        $website = $this->website($customer, $server, $this->image());
        $this->actingWith($this->user(Role::Owner, $customer));

        // No report yet: the panel does not know.
        $this->getJson("/api/v1/websites/{$website->id}")->assertOk()
            ->assertJsonPath('data.limitsNotApplied', null)
            ->assertJsonPath('data.bandwidthBlocked', false)
            ->assertJsonMissingPath('data.diskLimitApplied');

        $website->update(['limits_not_applied' => ['diskBytes', 'inodes'], 'bandwidth_blocked' => true]);
        $this->getJson("/api/v1/websites/{$website->id}")->assertOk()
            ->assertJsonPath('data.limitsNotApplied', ['diskBytes', 'inodes'])
            ->assertJsonPath('data.bandwidthBlocked', true);
        $this->getJson('/api/v1/websites')->assertOk()
            ->assertJsonPath('data.0.limitsNotApplied', ['diskBytes', 'inodes'])
            ->assertJsonPath('data.0.bandwidthBlocked', true);

        // The server applies all limits.
        $website->update(['limits_not_applied' => []]);
        $this->getJson("/api/v1/websites/{$website->id}")->assertOk()->assertJsonPath('data.limitsNotApplied', []);
    }

    public function test_power_actions_change_the_status(): void
    {
        $customer = $this->customer();
        $website = $this->website($customer, $this->server(), $this->image());
        $this->actingWith($this->user());

        $this->postJson("/api/v1/websites/{$website->id}/power", ['action' => 'stop'])->assertAccepted();
        $this->assertSame('stopping', $website->fresh()->status->value);
        $this->postJson("/api/v1/websites/{$website->id}/power", ['action' => 'explode'])->assertJsonValidationErrors('action');
    }

    public function test_a_staging_copy_is_a_new_website(): void
    {
        $customer = $this->customer();
        $website = $this->website($customer, $this->server(), $this->image(), 'www.acme.example');
        // The source is a member of a network. Its member address is for the source only.
        $website->forceFill(['mesh_address' => '10.207.1.1'])->save();
        $this->actingWith($this->user());

        $this->postJson("/api/v1/websites/{$website->id}/staging")->assertAccepted()->assertJsonPath('website.name', 'staging.acme.example');
        $this->assertSame([$website->id, null], [Website::where('name', 'staging.acme.example')->value('staging_of'), Website::where('name', 'staging.acme.example')->value('mesh_address')]);
        $this->postJson("/api/v1/websites/{$website->id}/staging")->assertJsonValidationErrors('name');
    }

    public function test_a_staging_copy_gets_only_its_own_domain(): void
    {
        // The source has two names. The copy must not get them: with the names of the source,
        // the edge proxy would send the visitors of the live website to the copy, or would
        // refuse the certificate rule of the copy.
        $website = $this->website($this->customer(), $this->server(), $this->image());
        $website->domains()->create(['name' => 'www.acme.example', 'kind' => DomainKind::Alias, 'verification_token' => 'cf-test', 'verified_at' => now()]);
        $this->actingWith($this->user());

        $response = $this->postJson("/api/v1/websites/{$website->id}/staging")->assertAccepted();

        $job = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame($response->json('website.id'), $job->payload['website']['id']);
        $this->assertSame([['name' => 'staging.acme.example', 'kind' => 'primary']], $job->payload['website']['domains']);
    }

    public function test_domains_redirect_or_alias_and_the_primary_stays(): void
    {
        $customer = $this->customer();
        $website = $this->website($customer, $this->server(), $this->image());
        $this->actingWith($this->user());

        $this->postJson("/api/v1/websites/{$website->id}/domains", ['name' => 'www.acme.example', 'kind' => 'redirect'])->assertAccepted();
        $this->postJson("/api/v1/websites/{$website->id}/domains", ['name' => 'www.acme.example', 'kind' => 'alias'])->assertJsonValidationErrors('name');
        $this->postJson("/api/v1/websites/{$website->id}/domains", ['name' => 'other.example', 'kind' => 'primary'])->assertJsonValidationErrors('kind');
        $this->deleteJson("/api/v1/websites/{$website->id}/domains/acme.example")->assertJsonValidationErrors('name');
        $this->deleteJson("/api/v1/websites/{$website->id}/domains/www.acme.example")->assertAccepted();
    }
}
