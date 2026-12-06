<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\DnsZone;
use App\Models\Image;
use App\Models\MailDomain;
use App\Models\Website;
use App\Plans\PlanFeatures;
use App\Services\Deploys\Deploys;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The plan switches of app/Plans/Features: each switch is on by default, and a plan with the
 * switch off refuses the feature where the customer uses it. The plan of the reseller of the
 * customer must also allow it. Also the limits of the disk operations and of the files.
 */
class PlanSwitchesTest extends TestCase
{
    private const WORDPRESS = ['title' => 'Acme', 'adminUser' => 'acme', 'adminEmail' => 'it@acme.example'];

    /** A running website of an owner whose plan has these features. */
    private function site(array $features = [], ?Customer $reseller = null): Website
    {
        $plan = $this->plan(['features' => $features]);
        $customer = $this->customer($plan, $reseller ? ['reseller_id' => $reseller->id] : []);

        return $this->website($customer, $this->server(), $this->image());
    }

    private function refused(TestResponse $response, string $text): void
    {
        $response->assertUnprocessable()->assertJsonValidationErrors('plan');
        $this->assertStringContainsString($text, $response->json('errors.plan.0'));
    }

    public function test_each_switch_is_on_by_default_so_a_plan_keeps_its_features(): void
    {
        $this->actingWith($this->user());
        // A new feature is off by default: own container images (ContainerImageTest).
        $keys = collect($this->getJson('/api/v1/plan-features')->assertOk()->json('data'))->where('kind', 'switch')->where('key', '!=', 'container_images');

        $this->assertSame([
            'dns',
            'email',
            'git_deploys',
            'page_cache',
            'self_restore',
            'staging',
            'terminal',
            'visitor_stats',
            'wordpress',
        ], $keys->pluck('key')->all());
        $this->assertTrue($keys->every(fn (array $f) => $f['default'] === true));
        $plan = $this->plan();
        foreach ($keys->pluck('key') as $key) {
            $this->assertTrue($plan->allows($key), $key);
        }
    }

    public function test_the_web_terminal_and_the_commands_need_the_switch_terminal(): void
    {
        $website = $this->site(['terminal' => false]);
        $this->actingWith($this->user(Role::Owner, $website->customer));

        $this->refused($this->postJson("/api/v1/websites/{$website->id}/terminal-sessions", ['cols' => 80, 'rows' => 24]), 'does not include the web terminal and commands');
        $this->refused($this->postJson("/api/v1/websites/{$website->id}/commands", ['command' => 'ls']), 'does not include the web terminal and commands');
        $this->assertSame(0, AgentJob::count());
        // An administrator gives the website a plan with the terminal: then it opens.
        $website->update(['plan_id' => $this->plan(['name' => 'Pro'])->id]);
        $this->postJson("/api/v1/websites/{$website->id}/terminal-sessions", ['cols' => 80, 'rows' => 24])->assertAccepted();
    }

    public function test_a_staging_copy_needs_the_switch_staging(): void
    {
        $website = $this->site(['staging' => false]);
        $this->actingWith($this->user(Role::Owner, $website->customer));

        $this->refused($this->postJson("/api/v1/websites/{$website->id}/staging"), 'The Business plan does not include staging copies.');
        $this->assertSame(1, Website::count());
    }

    public function test_wordpress_needs_the_switch_wordpress_for_a_new_website_and_for_the_tools(): void
    {
        $website = $this->site(['wordpress' => false]);
        $this->actingWith($this->user(Role::Owner, $website->customer));

        $this->refused($this->postJson('/api/v1/websites', ['name' => 'blog.example', 'imageId' => $website->image_id, 'wordpress' => self::WORDPRESS]), 'does not include WordPress');
        $this->refused($this->postJson("/api/v1/websites/{$website->id}/wordpress", self::WORDPRESS), 'does not include WordPress');
        $this->refused($this->patchJson("/api/v1/websites/{$website->id}/wordpress", ['autoUpdates' => 'minor']), 'does not include WordPress');
        $this->assertSame(1, Website::count());
        // A website with no WordPress needs no switch.
        $this->postJson('/api/v1/websites', ['name' => 'shop.example', 'imageId' => $website->image_id])->assertAccepted();
    }

    public function test_git_deploys_and_previews_need_the_switch_git_deploys(): void
    {
        $website = $this->site(['git_deploys' => false]);
        $this->actingWith($this->user(Role::Owner, $website->customer));

        $this->refused($this->putJson("/api/v1/websites/{$website->id}/deploy", ['repository' => 'https://github.com/acme/site.git', 'branch' => 'main']), 'does not include Git deploys');
        $this->refused($this->postJson("/api/v1/websites/{$website->id}/deploy/releases"), 'does not include Git deploys');
        $this->refused($this->putJson("/api/v1/websites/{$website->id}/previews", ['enabled' => true]), 'does not include Git deploys');
        // The webhook and the branch checks do not deploy a website of the plan.
        $this->assertFalse(Deploys::allowed($website->fresh()));
        $website->plan->update(['features' => ['git_deploys' => true]]);
        $this->assertTrue(Deploys::allowed($website->fresh()));
    }

    public function test_email_needs_the_switch_email(): void
    {
        $website = $this->site(['email' => false]);
        $customer = $website->customer;
        $this->actingWith($this->user(Role::Owner, $customer));
        $domain = MailDomain::create(['customer_id' => $customer->id, 'server_id' => $website->server_id, 'name' => 'acme.example', 'status' => MailDomain::ACTIVE, 'records' => []]);

        $this->refused($this->postJson('/api/v1/mail/domains', ['name' => 'mail.example']), 'The Business plan does not include email.');
        $this->refused($this->postJson('/api/v1/mail/mailboxes', ['domainId' => $domain->id, 'localPart' => 'info', 'quotaBytes' => 1024 ** 3]), 'does not include email');
        $this->refused($this->postJson('/api/v1/mail/aliases', ['domainId' => $domain->id, 'localPart' => 'sales', 'kind' => 'forwarder', 'destinations' => ['sales@example.com']]), 'does not include email');
        $this->assertSame(1, MailDomain::count());
    }

    public function test_dns_hosting_needs_the_switch_dns(): void
    {
        $website = $this->site(['dns' => false]);
        $customer = $website->customer;
        $this->actingWith($this->user(Role::Owner, $customer));
        $zone = DnsZone::create(['customer_id' => $customer->id, 'name' => 'acme.example', 'serial' => 2026112901, 'status' => DnsZone::ACTIVE]);

        $this->refused($this->postJson('/api/v1/dns-zones', ['name' => 'shop.example']), 'The Business plan does not include DNS hosting.');
        $this->refused($this->postJson("/api/v1/dns-zones/{$zone->id}/records", ['type' => 'A', 'name' => 'www', 'value' => '203.0.113.10', 'ttl' => 3600]), 'does not include DNS hosting');
        // The customer still sees the zone.
        $this->getJson("/api/v1/dns-zones/{$zone->id}")->assertOk();
    }

    public function test_only_an_owner_needs_the_switch_self_restore(): void
    {
        $reseller = $this->customer($this->plan(['name' => 'Reseller']), ['name' => 'Hosting Ltd', 'role' => 'reseller']);
        $website = $this->site(['self_restore' => false], $reseller);
        $restore = "/api/v1/websites/{$website->id}/snapshots/01JBQ3Z5K8N6T4W2X9Y7R5P3M4/restore";

        $this->actingWith($this->user(Role::Owner, $website->customer));
        $this->refused($this->postJson($restore, ['scope' => 'website']), 'does not include restores by the owners');
        // The reseller and the administrator get past the switch: the snapshot does not exist.
        $this->actingWith($this->user(Role::Reseller, $reseller));
        $this->postJson($restore, ['scope' => 'website'])->assertNotFound();
        $this->actingWith($this->user());
        $this->postJson($restore, ['scope' => 'website'])->assertNotFound();
    }

    public function test_the_plan_of_the_reseller_must_also_allow_the_switch(): void
    {
        $reseller = $this->customer($this->plan(['name' => 'Reseller', 'features' => ['terminal' => false]]), ['name' => 'Hosting Ltd', 'role' => 'reseller']);
        $website = $this->site([], $reseller);
        $this->actingWith($this->user(Role::Owner, $website->customer));

        $this->assertTrue($website->plan->allows('terminal'));
        $this->assertFalse(PlanFeatures::allows($website, 'terminal'));
        $this->refused($this->postJson("/api/v1/websites/{$website->id}/terminal-sessions", ['cols' => 80, 'rows' => 24]), 'The plan of the reseller does not include the web terminal and commands.');
    }

    public function test_the_plan_of_each_reseller_above_the_customer_must_allow_the_switch(): void
    {
        // Top (reseller) > Middle (reseller) > the owner. The API cannot make a reseller below
        // a reseller yet, so the test makes the second level in the database.
        $top = $this->customer($this->plan(['name' => 'Top', 'features' => ['staging' => false]]), ['name' => 'Top', 'role' => 'reseller']);
        $middle = $this->customer($this->plan(['name' => 'Middle']), ['name' => 'Middle', 'role' => 'reseller', 'reseller_id' => $top->id]);
        $website = $this->site([], $middle);
        $this->actingWith($this->user(Role::Owner, $website->customer));

        $this->assertSame(['Business', 'Middle', 'Top'], array_map(fn ($p) => $p->name, PlanFeatures::plansOf($website)));
        $this->assertTrue(PlanFeatures::allows($website, 'terminal'));
        $this->refused($this->postJson("/api/v1/websites/{$website->id}/staging"), 'The plan of the reseller does not include staging copies.');
        $this->assertSame(1, Website::count());
    }

    public function test_own_container_images_also_need_the_switch_in_the_plan_of_the_reseller(): void
    {
        // The registry: the panel must refuse the request before it asks the registry.
        Http::fake();
        $reseller = $this->customer($this->plan(['name' => 'Reseller']), ['name' => 'Hosting Ltd', 'role' => 'reseller']);
        $website = $this->site(['container_images' => true], $reseller);
        $customer = $website->customer;
        $image = $this->image(['name' => 'Shop', 'family' => 'custom', 'custom' => true, 'customer_id' => $customer->id, 'reference' => 'ghcr.io/acme/shop', 'tag' => '1.4', 'digest' => 'sha256:'.str_repeat('1', 64)]);
        $refusal = 'The plan of the reseller does not include own container images.';
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->assertTrue($customer->plan->allows('container_images'));
        $this->getJson('/api/v1/container-images')->assertOk()->assertJsonPath('canAdd', false);
        $this->refused($this->postJson('/api/v1/container-images', ['name' => 'Blog', 'reference' => 'ghcr.io/acme/blog', 'tag' => '1']), $refusal);
        $this->refused($this->patchJson("/api/v1/container-images/{$image->id}", ['containerPort' => 8080]), $refusal);
        $this->refused($this->postJson('/api/v1/websites', ['name' => 'shop.acme.example', 'imageId' => $image->id]), $refusal);
        Http::assertNothingSent();
        $this->assertSame(1, Image::where('customer_id', $customer->id)->count());
        $this->assertSame(1, Website::count());
        // An administrator is not limited.
        $this->actingWith($this->user());
        $this->patchJson("/api/v1/container-images/{$image->id}", ['containerPort' => 8080])->assertOk()->assertJsonPath('image.containerPort', 8080);
    }

    public function test_a_plan_sets_the_limits_of_the_disk_operations_and_of_the_files(): void
    {
        $plan = $this->plan();
        $website = $this->website($this->customer($plan), $this->server(), $this->image());
        $this->actingWith($this->user());
        $body = fn (array $limits) => ['name' => 'Business', 'websites' => 10, 'mailboxes' => 10, 'databases' => 10, 'phpExtensions' => ['opcache'], 'limits' => $limits + $plan->limits];

        $this->patchJson("/api/v1/plans/{$plan->id}", $body(['inodes' => 500]))->assertJsonValidationErrors('limits.inodes');
        $this->patchJson("/api/v1/plans/{$plan->id}", $body(['diskIops' => -1]))->assertJsonValidationErrors('limits.diskIops');
        $this->patchJson("/api/v1/plans/{$plan->id}", $body(['diskIops' => 800, 'inodes' => 200000]))->assertOk()
            ->assertJsonPath('limits.diskIops', 800)->assertJsonPath('limits.inodes', 200000);

        // The websites of the plan get the new limits.
        $job = AgentJob::where('action', AgentAction::SetLimits->value)->sole();
        $this->assertSame(800, $job->payload['limits']['diskIops']);
        $this->assertSame(200000, $job->payload['limits']['inodes']);
        $this->assertSame(200000, $website->fresh()->limits['inodes']);
    }

    public function test_an_administrator_sets_the_limits_of_the_disk_operations_and_of_the_files_of_a_website(): void
    {
        $website = $this->site();
        $limits = $website->limits;
        $this->actingWith($this->user());

        $this->patchJson("/api/v1/websites/{$website->id}", ['limits' => $limits + ['inodes' => 9999]])->assertJsonValidationErrors('limits.inodes');
        $this->patchJson("/api/v1/websites/{$website->id}", ['limits' => $limits + ['diskIops' => 300, 'inodes' => 0]])->assertOk()
            ->assertJsonPath('website.limits.diskIops', 300);
        $job = AgentJob::where('action', AgentAction::SetLimits->value)->sole();
        $this->assertSame(300, $job->payload['limits']['diskIops']);
        $this->assertSame(0, $job->payload['limits']['inodes']);
    }
}
