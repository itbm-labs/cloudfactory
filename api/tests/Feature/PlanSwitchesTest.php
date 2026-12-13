<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\DnsZone;
use App\Models\Image;
use App\Models\MailDomain;
use App\Models\Website;
use App\Plans\PlanFeatures;
use App\Services\Deploys\Deploys;
use App\Services\JobOutcome;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The plan switches of app/Plans/Features: each switch that existed before the plan features is
 * on by default, and a plan with the switch off refuses the feature where the customer uses it.
 * The plan of the reseller of the customer must also allow it. Also the limits of the disk
 * operations and of the files.
 */
class PlanSwitchesTest extends TestCase
{
    private const WORDPRESS = ['title' => 'Acme', 'adminUser' => 'acme', 'adminEmail' => 'it@acme.example'];

    private const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGtQx2bS8ZJ4Wm1bZ7zO0Zr3wq8yXc2v1q9w8mL3h4kP owner@laptop';

    private const SECOND_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIJ7m0Yv0Hj8d1bqQn5x9sP1rZ2y3w4v5u6t7s8r9q0p me@laptop';

    /** A running website of an owner whose plan has these features. */
    private function site(array $features = [], ?Customer $reseller = null, array $attributes = []): Website
    {
        $plan = $this->plan(['features' => $features]);
        $customer = $this->customer($plan, $reseller ? ['reseller_id' => $reseller->id] : []);

        return $this->website($customer, $this->server(), $this->image(), 'acme.example', $attributes);
    }

    /** The agent did the job of the response. */
    private function done(TestResponse $response): TestResponse
    {
        app(JobOutcome::class)->finish(AgentJob::findOrFail($response->assertAccepted()->json('job.id')), JobState::Succeeded);

        return $response;
    }

    private function refused(TestResponse $response, string $text): void
    {
        $response->assertUnprocessable()->assertJsonValidationErrors('plan');
        $this->assertStringContainsString($text, $response->json('errors.plan.0'));
    }

    public function test_each_switch_is_on_by_default_so_a_plan_keeps_its_features(): void
    {
        $this->actingWith($this->user());
        // A new feature is off by default: own container images (ContainerImageTest) and the SSH shell.
        $keys = collect($this->getJson('/api/v1/plan-features')->assertOk()->json('data'))->where('kind', 'switch')->whereNotIn('key', ['container_images', 'ssh_shell']);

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

    public function test_the_ssh_shell_is_off_by_default_and_needs_the_switch_ssh_shell(): void
    {
        $this->assertFalse($this->plan()->allows('ssh_shell'));
        $website = $this->site([], null, ['sftp_keys' => [self::KEY]]);
        $url = "/api/v1/websites/{$website->id}/sftp";
        $owner = $this->actingWith($this->user(Role::Owner, $website->customer));

        $this->refused($this->putJson($url, ['enabled' => true, 'shell' => true]), 'The Business plan does not include the SSH shell.');
        // The shell needs the switch also while SFTP is off.
        $this->refused($this->putJson($url, ['enabled' => false, 'shell' => true]), 'The Business plan does not include the SSH shell.');
        // The reseller must also allow it.
        $reseller = $this->customer($this->plan(['name' => 'Reseller']), ['name' => 'Hosting Ltd', 'role' => 'reseller']);
        $website->plan->update(['features' => ['ssh_shell' => true]]);
        $website->customer->update(['reseller_id' => $reseller->id]);
        // A request loads the signed-in user again, with its customer below the reseller now. The
        // owner knows its reseller, so the message names it (ProviderNames).
        $this->actingWith($owner->fresh());
        $this->refused($this->putJson($url, ['enabled' => true, 'shell' => true]), 'The plan of Hosting Ltd does not include the SSH shell.');
        $this->refused($this->putJson($url, ['enabled' => false, 'shell' => true]), 'The plan of Hosting Ltd does not include the SSH shell.');
        $this->assertSame(0, AgentJob::count());
        // SFTP with no shell, and SFTP off, need no switch.
        $this->done($this->putJson($url, ['enabled' => true, 'shell' => false]));
        $this->done($this->putJson($url, ['enabled' => false]));
        $this->assertSame([[true, false], [false, false]], AgentJob::orderBy('id')->get()->map(fn (AgentJob $j) => [$j->payload['enabled'], $j->payload['shell']])->all());

        // A website whose shell is on keeps it while SFTP is off: a change of the plan of the
        // reseller does not turn it off.
        $website->update(['sftp_shell' => true]);
        $this->done($this->putJson($url, ['enabled' => false])->assertJsonPath('sftp.shell', true));
        $this->assertTrue($website->fresh()->sftp_shell);
        // A request for the shell needs the switch. A request that turns on SFTP and does not
        // give the shell turns off the shell.
        $this->refused($this->putJson($url, ['enabled' => true, 'shell' => true]), 'The plan of Hosting Ltd does not include the SSH shell.');
        $this->assertSame(0, AuditEntry::where('action', 'Turned off the SSH shell')->count());
        $this->done($this->putJson($url, ['enabled' => true]));
        $this->assertSame([true, false], [$website->fresh()->sftp_enabled, $website->fresh()->sftp_shell]);
        $this->assertSame(1, AuditEntry::where('action', 'Turned off the SSH shell')->count());
        // A change of the keys does not turn on the shell or SFTP, so it needs no switch.
        $website->refresh()->update(['sftp_shell' => true]);
        $this->done($this->putJson($url, ['enabled' => true, 'authorizedKeys' => [self::KEY, self::SECOND_KEY]]));
        $this->done($this->putJson($url, ['enabled' => true, 'shell' => true, 'authorizedKeys' => [self::KEY]]));
        $this->assertSame([true, true, [self::KEY]], [$website->fresh()->sftp_enabled, $website->fresh()->sftp_shell, $website->fresh()->sftp_keys]);
        $reseller->plan->update(['features' => ['ssh_shell' => true]]);
        $this->done($this->putJson($url, ['enabled' => false]));
        $this->done($this->putJson($url, ['enabled' => true]));
        $this->assertTrue(AgentJob::orderByDesc('id')->first()->payload['shell']);

        // Only a built-in image can have the shell.
        $website->image->update(['custom' => true]);
        $this->done($this->putJson($url, ['enabled' => false, 'shell' => false]));
        $this->putJson($url, ['enabled' => false, 'shell' => true])->assertJsonValidationErrors(['shell' => 'The SSH shell needs a built-in image of Cloudfactory.']);
        $this->putJson($url, ['enabled' => true, 'shell' => true])->assertJsonValidationErrors(['shell' => 'The SSH shell needs a built-in image of Cloudfactory.']);
        $website->refresh()->update(['sftp_shell' => true]);
        $this->done($this->putJson($url, ['enabled' => true]));
        $this->assertSame([true, false], [$website->fresh()->sftp_enabled, $website->fresh()->sftp_shell]);
    }

    public function test_a_plan_with_no_ssh_shell_and_an_image_with_no_shell_turn_off_the_shell(): void
    {
        $website = $this->site(['ssh_shell' => true], null, ['sftp_enabled' => true, 'sftp_keys' => [self::KEY], 'sftp_shell' => true]);
        $other = $this->website($website->customer, $website->server, $website->image, 'second.example');
        $this->actingWith($this->user());
        $body = ['name' => 'Business', 'websites' => 10, 'mailboxes' => 10, 'databases' => 10, 'phpExtensions' => ['opcache'], 'limits' => $website->plan->limits];

        // A plan that keeps the shell sends nothing for it.
        $this->patchJson("/api/v1/plans/{$website->plan_id}", $body + ['features' => ['ssh_shell' => true]])->assertOk();
        $this->assertSame(0, AgentJob::where('action', AgentAction::SetSftp->value)->count());
        $this->patchJson("/api/v1/plans/{$website->plan_id}", $body + ['features' => ['ssh_shell' => false]])->assertOk();
        $job = AgentJob::where('action', AgentAction::SetSftp->value)->sole();
        $this->assertSame([$website->id, 'Turn off the SSH shell of acme.example'], [$job->website_id, $job->title]);
        $this->assertSame(['authorizedKeys' => [self::KEY], 'enabled' => true, 'shell' => false, 'unixUser' => $website->unix_user, 'websiteId' => $website->id],
            collect($job->payload)->sortKeys()->all());
        app(JobOutcome::class)->finish($job, JobState::Succeeded);
        $this->assertSame([true, false], [$website->fresh()->sftp_enabled, $website->fresh()->sftp_shell]);
        $this->assertFalse($other->fresh()->sftp_shell);

        // A website that moves to a plan with no shell.
        $website->refresh()->update(['sftp_shell' => true]);
        $this->patchJson("/api/v1/websites/{$website->id}", ['planId' => $this->plan(['name' => 'Starter'])->id])->assertOk();
        $this->assertSame(2, AgentJob::where('action', AgentAction::SetSftp->value)->count());
        app(JobOutcome::class)->finish(AgentJob::where('action', AgentAction::SetSftp->value)->latest('id')->first(), JobState::Succeeded);

        // A change to an image that is not built in.
        $website->refresh()->update(['plan_id' => $this->plan(['name' => 'Pro', 'features' => ['ssh_shell' => true]])->id, 'sftp_shell' => true]);
        $custom = $this->image(['name' => 'Acme image', 'family' => 'frankenphp', 'custom' => true, 'reference' => 'registry.example/acme/php']);
        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $custom->id])->assertAccepted();
        $this->assertFalse(AgentJob::where('action', AgentAction::SetSftp->value)->latest('id')->first()->payload['shell']);
        $this->assertSame(3, AgentJob::where('action', AgentAction::SetSftp->value)->count());
        // A change to a built-in image keeps the shell.
        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $this->image(['tag' => '8.4.1-1'])->id])->assertAccepted();
        $this->assertSame(3, AgentJob::where('action', AgentAction::SetSftp->value)->count());
    }

    public function test_the_plan_of_the_reseller_does_not_turn_off_the_shell_of_a_website(): void
    {
        $reseller = $this->customer($this->plan(['name' => 'Reseller']), ['name' => 'Hosting Ltd', 'role' => 'reseller']);
        $website = $this->site(['ssh_shell' => true], $reseller, ['sftp_enabled' => true, 'sftp_keys' => [self::KEY], 'sftp_shell' => true]);
        $this->actingWith($this->user());
        $body = ['name' => 'Business', 'websites' => 10, 'mailboxes' => 10, 'databases' => 10, 'phpExtensions' => ['opcache'], 'limits' => $website->plan->limits];

        // The plan of the reseller has no SSH shell. A change of the plan of the website and a
        // change to a built-in image keep the shell. The panel refuses its sessions (SshSessionTest).
        $this->patchJson("/api/v1/plans/{$website->plan_id}", $body + ['features' => ['ssh_shell' => true]])->assertOk();
        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $this->image(['tag' => '8.4.1-1'])->id])->assertAccepted();
        $this->assertSame(0, AgentJob::where('action', AgentAction::SetSftp->value)->count());
        $this->assertTrue($website->fresh()->sftp_shell);
        // The plan of the website still turns off the shell.
        $this->patchJson("/api/v1/plans/{$website->plan_id}", $body + ['features' => ['ssh_shell' => false]])->assertOk();
        $this->assertFalse(AgentJob::where('action', AgentAction::SetSftp->value)->sole()->payload['shell']);
    }

    public function test_the_shell_off_keeps_a_change_of_sftp_that_is_not_complete(): void
    {
        $website = $this->site(['ssh_shell' => true], null, ['sftp_enabled' => true, 'sftp_keys' => [self::KEY, self::SECOND_KEY], 'sftp_shell' => true]);
        $url = "/api/v1/websites/{$website->id}/sftp";
        $this->actingWith($this->user());
        $body = ['name' => 'Business', 'websites' => 10, 'mailboxes' => 10, 'databases' => 10, 'phpExtensions' => ['opcache'], 'limits' => $website->plan->limits];

        // The owner removes a key and turns off SFTP. Before the agent does it, the plan loses
        // the shell. The job that turns off the shell does not turn SFTP and the key on again.
        $this->putJson($url, ['enabled' => false, 'authorizedKeys' => [self::SECOND_KEY]])->assertAccepted();
        $this->patchJson("/api/v1/plans/{$website->plan_id}", $body + ['features' => ['ssh_shell' => false]])->assertOk();
        $jobs = AgentJob::where('action', AgentAction::SetSftp->value)->orderBy('id')->get();
        $this->assertSame('Turn off the SSH shell of acme.example', $jobs[1]->title);
        $this->assertSame([false, false, [self::SECOND_KEY]], [$jobs[1]->payload['enabled'], $jobs[1]->payload['shell'], $jobs[1]->payload['authorizedKeys']]);
        $jobs->each(fn (AgentJob $j) => app(JobOutcome::class)->finish($j, JobState::Succeeded));
        $this->assertSame([false, false, [self::SECOND_KEY]], [$website->fresh()->sftp_enabled, $website->fresh()->sftp_shell, $website->fresh()->sftp_keys]);

        // The owner turns on SFTP with the shell. Before the agent does it, the website gets an
        // image that is not built in: the panel turns off the shell of the job.
        $website->plan->refresh()->update(['features' => ['ssh_shell' => true]]);
        $this->putJson($url, ['enabled' => true, 'shell' => true])->assertAccepted();
        $custom = $this->image(['name' => 'Acme image', 'family' => 'frankenphp', 'custom' => true, 'reference' => 'registry.example/acme/php']);
        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['imageId' => $custom->id])->assertAccepted();
        $revoke = AgentJob::where('action', AgentAction::SetSftp->value)->latest('id')->first();
        $this->assertSame(['Turn off the SSH shell of acme.example', true, false, [self::SECOND_KEY]], [$revoke->title, $revoke->payload['enabled'], $revoke->payload['shell'], $revoke->payload['authorizedKeys']]);
        // The owner cannot turn the shell on again before the agent turns it off.
        $this->putJson($url, ['enabled' => true, 'shell' => true])->assertJsonValidationErrors(['shell' => 'The SSH shell needs a built-in image of Cloudfactory.']);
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
        $this->refused($this->postJson("/api/v1/websites/{$website->id}/terminal-sessions", ['cols' => 80, 'rows' => 24]), 'The plan of Hosting Ltd does not include the web terminal and commands.');
    }

    public function test_the_plan_of_each_reseller_above_the_customer_must_allow_the_switch(): void
    {
        // Top (reseller) > Middle (reseller) > the owner. The test makes the second level in the
        // database. The owner does not know Top, so the message names its provider Middle.
        $top = $this->customer($this->plan(['name' => 'Top', 'features' => ['staging' => false]]), ['name' => 'Top', 'role' => 'reseller']);
        $middle = $this->customer($this->plan(['name' => 'Middle']), ['name' => 'Middle', 'role' => 'reseller', 'reseller_id' => $top->id]);
        $website = $this->site([], $middle);
        $this->actingWith($this->user(Role::Owner, $website->customer));

        $this->assertSame(['Business', 'Middle', 'Top'], array_map(fn ($p) => $p->name, PlanFeatures::plansOf($website)));
        $this->assertTrue(PlanFeatures::allows($website, 'terminal'));
        $this->refused($this->postJson("/api/v1/websites/{$website->id}/staging"), 'Middle cannot give staging copies now.');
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
        $refusal = 'The plan of Hosting Ltd does not include own container images.';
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
