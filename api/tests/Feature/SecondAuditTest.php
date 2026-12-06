<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Http\Controllers\Api\AuthController;
use App\Models\AgentJob;
use App\Models\Setting;
use App\Models\User;
use App\Services\AgentClient;
use App\Services\JobOutcome;
use App\Services\Totp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The findings of the second full audit (F01, F05, F08, F09 and F10). */
class SecondAuditTest extends TestCase
{
    private const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGtQx2bS8ZJ4Wm1bZ7zO0Zr3wq8yXc2v1q9w8mL3h4kP owner@laptop';

    /** A sign-in session, which has the name that the API checks. */
    private function signIn(User $user): string
    {
        return AuthController::sessionToken($user, now()->addHour())->plainTextToken;
    }

    private function finish(AgentJob $job): void
    {
        app(JobOutcome::class)->finish($job, JobState::Succeeded);
    }

    /**
     * F01: the owner of a website that the panel could not make must not change its files
     * before "Try again", which makes the directories of the website again as root.
     */
    public function test_sftp_does_not_turn_on_for_a_website_that_the_panel_could_not_make(): void
    {
        $website = $this->website($this->customer(), $this->server(), $this->image(), 'acme.example', ['status' => 'failed']);
        $this->actingWith($this->user());
        $url = "/api/v1/websites/{$website->id}/sftp";

        $this->putJson($url, ['enabled' => true, 'authorizedKeys' => [self::KEY]])
            ->assertUnprocessable()->assertJsonValidationErrors('website');
        $this->assertSame(0, AgentJob::count());
        // The owner can still turn SFTP off.
        $this->putJson($url, ['enabled' => false])->assertAccepted();
    }

    /**
     * F05: a suspended customer has no SFTP access. The access comes back with the same keys and
     * the same SSH shell.
     */
    public function test_a_suspension_turns_off_sftp_and_its_end_turns_it_on_again(): void
    {
        $customer = $this->customer($this->plan(['features' => ['ssh_shell' => true]]));
        $server = $this->server();
        $withSftp = $this->website($customer, $server, $this->image(), 'acme.example', ['sftp_enabled' => true, 'sftp_keys' => [self::KEY], 'sftp_shell' => true]);
        $noSftp = $this->website($customer, $server, $this->image(), 'second.example', ['sftp_keys' => [self::KEY]]);
        $this->actingWith($this->user());

        $this->patchJson("/api/v1/customers/{$customer->id}", ['suspended' => true])->assertOk();
        $off = AgentJob::where('action', AgentAction::SetSftp->value)->sole();
        $this->assertSame($withSftp->id, $off->website_id);
        $this->assertFalse($off->payload['enabled']);
        $this->assertSame([self::KEY], $off->payload['authorizedKeys']);
        $this->assertTrue($off->payload['shell']);
        $this->finish($off);
        $withSftp->refresh();
        $this->assertFalse($withSftp->sftp_enabled);
        $this->assertTrue($withSftp->sftp_closed_by_suspension);
        $this->assertSame([self::KEY], $withSftp->sftp_keys);
        $this->assertTrue($withSftp->sftp_shell);

        // Nobody turns SFTP on while the suspension continues.
        $this->putJson("/api/v1/websites/{$withSftp->id}/sftp", ['enabled' => true])
            ->assertStatus(409)->assertJsonPath('message', 'This customer is suspended. Lift the suspension before you turn on SFTP.');

        $this->patchJson("/api/v1/customers/{$customer->id}", ['suspended' => false])->assertOk();
        $on = AgentJob::where('action', AgentAction::SetSftp->value)->latest('id')->first();
        $this->assertNotSame($off->id, $on->id);
        $this->assertSame([$withSftp->id, true, [self::KEY], true], [$on->website_id, $on->payload['enabled'], $on->payload['authorizedKeys'], $on->payload['shell']]);
        $this->finish($on);
        $withSftp->refresh();
        $this->assertTrue($withSftp->sftp_enabled);
        $this->assertFalse($withSftp->sftp_closed_by_suspension);
        $this->assertTrue($withSftp->sftp_shell);
        // The website that had no SFTP gets none.
        $this->assertSame(2, AgentJob::where('action', AgentAction::SetSftp->value)->count());
        $this->assertFalse($noSftp->fresh()->sftp_enabled);
    }

    /**
     * F05: the end of a suspension turns on SFTP with the SSH shell only when the plans and the
     * image still allow the shell.
     */
    public function test_the_end_of_a_suspension_turns_on_no_shell_that_the_plans_do_not_allow(): void
    {
        $reseller = $this->customer($this->plan(['name' => 'Reseller', 'features' => ['ssh_shell' => true]]), ['role' => 'reseller', 'name' => 'Host Ltd']);
        $customer = $this->customer($this->plan(['features' => ['ssh_shell' => true]]), ['reseller_id' => $reseller->id]);
        $website = $this->website($customer, $this->server(), $this->image(), 'acme.example', ['sftp_enabled' => true, 'sftp_keys' => [self::KEY], 'sftp_shell' => true]);
        $this->actingWith($this->user());

        $this->patchJson("/api/v1/customers/{$customer->id}", ['suspended' => true])->assertOk();
        $this->finish(AgentJob::where('action', AgentAction::SetSftp->value)->sole());
        // A change of the plan of the reseller does not turn off the shell of the website.
        $reseller->plan->update(['features' => ['ssh_shell' => false]]);
        $this->patchJson("/api/v1/customers/{$customer->id}", ['suspended' => false])->assertOk();
        $on = AgentJob::where('action', AgentAction::SetSftp->value)->latest('id')->first();
        $this->assertSame([true, false], [$on->payload['enabled'], $on->payload['shell']]);
        $this->finish($on);
        $this->assertSame([true, false], [$website->fresh()->sftp_enabled, $website->fresh()->sftp_shell]);
    }

    /**
     * F05: the job that turns off SFTP for a suspension keeps the SSH shell, also when the plans
     * do not allow the shell now. The shell comes back when the suspension ends and the plans
     * allow it again.
     */
    public function test_a_suspension_keeps_the_shell_for_a_plan_that_allows_it_again_at_the_end(): void
    {
        $reseller = $this->customer($this->plan(['name' => 'Reseller', 'features' => ['ssh_shell' => false]]), ['role' => 'reseller', 'name' => 'Host Ltd']);
        $customer = $this->customer($this->plan(['features' => ['ssh_shell' => true]]), ['reseller_id' => $reseller->id]);
        $website = $this->website($customer, $this->server(), $this->image(), 'acme.example', ['sftp_enabled' => true, 'sftp_keys' => [self::KEY], 'sftp_shell' => true]);
        $this->actingWith($this->user());

        $this->patchJson("/api/v1/customers/{$customer->id}", ['suspended' => true])->assertOk();
        $off = AgentJob::where('action', AgentAction::SetSftp->value)->sole();
        $this->assertSame([false, true], [$off->payload['enabled'], $off->payload['shell']]);
        $this->finish($off);
        $this->assertSame([false, true], [$website->fresh()->sftp_enabled, $website->fresh()->sftp_shell]);

        // The plan of the reseller gets the shell again while the customer is suspended.
        $reseller->plan->update(['features' => ['ssh_shell' => true]]);
        $this->patchJson("/api/v1/customers/{$customer->id}", ['suspended' => false])->assertOk();
        $on = AgentJob::where('action', AgentAction::SetSftp->value)->latest('id')->first();
        $this->assertSame([true, true], [$on->payload['enabled'], $on->payload['shell']]);
        $this->finish($on);
        $this->assertSame([true, true], [$website->fresh()->sftp_enabled, $website->fresh()->sftp_shell]);
    }

    /** F05: the suspension of a reseller turns off SFTP for the websites of its customers. */
    public function test_the_suspension_of_a_reseller_turns_off_sftp_of_its_customers(): void
    {
        $plan = $this->plan();
        $reseller = $this->customer($plan, ['role' => 'reseller', 'name' => 'Host Ltd']);
        $customer = $this->customer($plan, ['reseller_id' => $reseller->id]);
        $website = $this->website($customer, $this->server(), $this->image(), 'acme.example', ['sftp_enabled' => true, 'sftp_keys' => [self::KEY]]);
        $this->actingWith($this->user());

        $this->patchJson("/api/v1/customers/{$reseller->id}", ['suspended' => true])->assertOk();
        $job = AgentJob::where('action', AgentAction::SetSftp->value)->sole();
        $this->assertSame([$website->id, false], [$job->website_id, $job->payload['enabled']]);
    }

    /** A website that the panel could not make has no container to start when a suspension ends. */
    public function test_the_end_of_a_suspension_does_not_start_a_website_that_the_panel_could_not_make(): void
    {
        $customer = $this->customer(null, ['suspended' => true, 'suspended_by' => 'administrator']);
        $website = $this->website($customer, $this->server(), $this->image(), 'acme.example', ['status' => 'failed', 'stopped_by_suspension' => true, 'sftp_closed_by_suspension' => true, 'sftp_keys' => [self::KEY]]);
        $this->actingWith($this->user());

        $this->patchJson("/api/v1/customers/{$customer->id}", ['suspended' => false])->assertOk();
        $this->assertSame(0, AgentJob::count());
        $website->refresh();
        $this->assertSame(['failed', false, false], [$website->status->value, $website->stopped_by_suspension, $website->sftp_closed_by_suspension]);
    }

    /** F09: a stolen session of one administrator cannot take the other administrator accounts. */
    public function test_a_change_to_an_administrator_needs_the_password_and_a_code(): void
    {
        $admin = $this->user();
        $other = $this->user();
        $secret = $this->totp($admin);
        $session = $this->signIn($admin);
        $url = "/api/v1/users/{$other->id}/reset-password";

        $this->withToken($session)->postJson($url, ['removeTotp' => true])
            ->assertUnprocessable()->assertJsonValidationErrors(['password' => 'Type your password to confirm this change.']);
        $this->withToken($session)->postJson($url, ['password' => 'wrong', 'totp' => Totp::code($secret)])
            ->assertUnprocessable()->assertJsonValidationErrors(['password' => 'The password is not correct.']);
        $this->withToken($session)->postJson($url, ['password' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors(['totp' => 'The code is not correct.']);
        $this->assertFalse((bool) $other->fresh()->must_change_password);

        $this->withToken($session)->postJson($url, ['password' => 'password', 'totp' => Totp::code($secret)])
            ->assertOk()->assertJsonPath('mustChangePassword', true);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Reset password of administrator', 'target' => $other->email]);

        // The other administrator sees the change. The administrator who made it does not.
        $this->withToken($session)->getJson('/api/v1/me')->assertOk()->assertJsonPath('securityNotices', []);
        $this->app['auth']->forgetGuards();
        $this->actingWith($other->fresh(), ['*']);
        $this->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('securityNotices.0.action', 'Reset password of administrator')
            ->assertJsonPath('securityNotices.0.target', $other->email)
            ->assertJsonPath('securityNotices.0.actor', $admin->name);
    }

    public function test_a_new_administrator_gets_no_notice_about_its_own_account(): void
    {
        $admin = $this->user();
        $other = $this->user();
        $secret = $this->totp($admin);
        $session = $this->signIn($admin);
        $this->withToken($session)->postJson('/api/v1/users', ['name' => 'New', 'email' => 'new-admin@example.com', 'customerId' => null, 'password' => 'password', 'totp' => Totp::code($secret)])
            ->assertCreated();
        $this->app['auth']->forgetGuards();
        $this->actingWith(User::where('email', 'new-admin@example.com')->firstOrFail(), ['*']);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('securityNotices', []);
        // A different administrator sees that the account was made.
        $this->app['auth']->forgetGuards();
        $this->actingWith($other, ['*']);
        $this->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('securityNotices.0.action', 'Created administrator')
            ->assertJsonPath('securityNotices.0.target', 'new-admin@example.com');
    }

    public function test_wrong_passwords_for_a_change_to_an_administrator_start_a_wait(): void
    {
        $admin = $this->user();
        $other = $this->user();
        $this->totp($admin);
        $session = $this->signIn($admin);
        for ($i = 0; $i < 5; $i++) {
            $this->withToken($session)->postJson("/api/v1/users/{$other->id}/reset-password", ['password' => 'wrong'])->assertUnprocessable();
        }
        $this->withToken($session)->postJson("/api/v1/users/{$other->id}/reset-password", ['password' => 'password'])
            ->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_a_change_to_a_user_of_a_customer_needs_no_password(): void
    {
        $customer = $this->customer();
        $user = $this->user(Role::Owner, $customer);
        $this->actingWith($this->user());
        $this->postJson("/api/v1/users/{$user->id}/reset-password")->assertOk();
        $this->assertDatabaseHas('audit_entries', ['action' => 'Reset password', 'target' => $user->email]);
    }

    /** F09: administrators and resellers turn on TOTP before they work in a sign-in session. */
    public function test_an_administrator_and_a_reseller_must_set_up_totp(): void
    {
        $reseller = $this->customer(null, ['role' => 'reseller', 'name' => 'Host Ltd']);
        foreach ([$this->user(), $this->user(Role::Reseller, $reseller)] as $user) {
            $session = $this->signIn($user);
            $this->withToken($session)->getJson('/api/v1/websites')
                ->assertForbidden()->assertJsonPath('code', 'totp_setup_required');
            $this->withToken($session)->getJson('/api/v1/me')->assertOk()->assertJsonPath('totpSetupRequired', true);

            // The user can set up TOTP, and then use the panel.
            $secret = $this->withToken($session)->postJson('/api/v1/me/totp/setup')->assertOk()->json('secret');
            $this->withToken($session)->postJson('/api/v1/me/totp/enable', ['password' => 'password', 'code' => Totp::code($secret)])->assertNoContent();
            $this->app['auth']->forgetGuards();
            $this->withToken($session)->getJson('/api/v1/websites')->assertOk();
            $this->withToken($session)->getJson('/api/v1/me')->assertOk()->assertJsonPath('totpSetupRequired', false);
            $this->app['auth']->forgetGuards();
        }
    }

    public function test_the_totp_rule_is_only_for_sign_in_sessions_of_administrators_and_resellers(): void
    {
        // A website owner selects TOTP freely.
        $owner = $this->user(Role::Owner, $this->customer());
        $this->withToken($this->signIn($owner))->getJson('/api/v1/websites')->assertOk();
        $this->app['auth']->forgetGuards();

        // An API token of an administrator continues to work.
        $admin = $this->user();
        $token = $admin->createToken('Terraform', ['websites:read'], now()->addDay())->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/websites')->assertOk();
        $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('totpSetupRequired', false);
        $this->app['auth']->forgetGuards();

        // The setting for development turns the rule off.
        config(['cloudfactory.require_totp' => false]);
        $this->withToken($this->signIn($admin))->getJson('/api/v1/websites')->assertOk();
    }

    /** F10: the answer for a record that the user cannot see does not show internal names. */
    public function test_a_customer_does_not_see_paths_and_addresses_of_the_server_in_a_job_error(): void
    {
        $customer = $this->customer();
        $website = $this->website($customer, $this->server(), $this->image());
        $job = fn (string $error) => AgentJob::create([
            'action' => AgentAction::CreateWebsite, 'state' => JobState::Failed, 'title' => 'Create website', 'steps' => ['Create Unix user', 'Configure edge proxy'], 'step' => 1,
            'error' => $error, 'website_id' => $website->id, 'server_id' => $website->server_id, 'payload' => [],
        ]);
        $socket = $job('Configure edge proxy: caddy: Get "http://caddy/config/apps/http/servers/edge": dial unix /var/lib/cloudfactory/caddy-admin/admin.sock: connect: no such file or directory');
        $plain = $job('the website did not answer in 90 seconds');
        $this->actingWith($this->user(Role::Owner, $customer), ['websites:read']);
        $this->getJson("/api/v1/jobs/{$socket->id}")->assertOk()
            ->assertJsonPath('data.error', 'The step "Configure edge proxy" failed on the server. Your provider can see the details.');
        $this->getJson("/api/v1/jobs/{$plain->id}")->assertOk()->assertJsonPath('data.error', 'the website did not answer in 90 seconds');
        // An administrator sees the full text.
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(), ['*']);
        $this->getJson("/api/v1/jobs/{$socket->id}")->assertOk()->assertJsonPath('data.error', $socket->error);
    }

    public function test_not_found_does_not_show_class_names(): void
    {
        $this->actingWith($this->user());
        $this->getJson('/api/v1/websites/01JBQ3Z5K8N6T4W2X9Y7R5P3M1')
            ->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->getJson('/api/v1/servers/01JBQ3Z5K8N6T4W2X9Y7R5P3M1')
            ->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        // A website of a different customer gives the same answer.
        $website = $this->website($this->customer(), $this->server(), $this->image());
        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Owner, $this->customer(null, ['name' => 'Other Ltd'])));
        $this->getJson("/api/v1/websites/{$website->id}")->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }

    private const POLICY = ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => 's3:s3.amazonaws.com/backups'];

    private const SHARED = ['AWS_ACCESS_KEY_ID' => 'AKIASHARED', 'AWS_SECRET_ACCESS_KEY' => 'shared-secret'];

    private const OWN = ['AWS_ACCESS_KEY_ID' => 'AKIAWEB1', 'AWS_SECRET_ACCESS_KEY' => 'web-1-secret'];

    /** The credentials that the agent of the server of a job gets, with no repository password. */
    private function sentCredentials(string $jobId): array
    {
        $sent = null;
        Http::fake(function ($request) use (&$sent) {
            $sent = (array) $request->data()['credentials'];

            return Http::response(['jobId' => 'x']);
        });
        app(AgentClient::class)->send(AgentJob::with('server')->findOrFail($jobId));
        unset($sent['RESTIC_PASSWORD']);

        return $sent;
    }

    /** F08: a server with its own key for the object storage gets that key, and no other server gets it. */
    public function test_a_server_gets_only_its_own_storage_key(): void
    {
        $one = $this->server(['name' => 'web-1', 'certificate_pem' => 'x', 'certificate_fingerprint' => str_repeat('a', 64)]);
        $two = $this->server(['name' => 'web-2', 'certificate_pem' => 'x', 'certificate_fingerprint' => str_repeat('b', 64)]);
        $this->server(['name' => 'db-1', 'roles' => ['database']]);
        $first = $this->website($this->customer(), $one, $this->image(), 'one.example');
        $second = $this->website($first->customer, $two, $first->image, 'two.example');
        $this->actingWith($this->user());
        $this->putJson('/api/v1/backup-policy', self::POLICY + ['credentials' => self::SHARED])->assertOk()
            ->assertJsonPath('servers.0', ['serverId' => $one->id, 'server' => 'web-1', 'repository' => self::POLICY['target'].'/servers/'.$one->id, 'credentialNames' => []])
            ->assertJsonCount(2, 'servers');

        $url = "/api/v1/backup-policy/servers/{$one->id}/credentials";
        $this->putJson($url, ['credentials' => ['PATH' => '/tmp']])->assertJsonValidationErrors('credentials.PATH');
        $this->putJson($url, ['credentials' => []])->assertJsonValidationErrors('credentials');
        $this->putJson($url, ['credentials' => self::OWN])->assertOk()
            ->assertJsonPath('servers.0.credentialNames', ['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY'])
            ->assertJsonPath('servers.1.credentialNames', [])
            ->assertJsonMissingPath('servers.0.credentials')->assertDontSee('web-1-secret');
        $this->assertDatabaseHas('audit_entries', ['action' => 'Set storage key of server', 'target' => 'web-1']);
        // The key is encrypted at rest, and the API does not show it with the server.
        $this->assertStringNotContainsString('web-1-secret', (string) DB::table('servers')->where('id', $one->id)->value('backup_credentials'));
        $this->getJson("/api/v1/servers/{$one->id}")->assertOk()->assertDontSee('AKIAWEB1')->assertJsonMissingPath('data.backupCredentials');

        $backup = function ($website) {
            // A website has one backup or restore at a time, so the jobs from before are complete.
            AgentJob::whereIn('state', ['queued', 'running'])->update(['state' => 'succeeded']);

            return $this->postJson("/api/v1/websites/{$website->id}/snapshots")->assertAccepted()->json('job.id');
        };
        $this->assertSame(self::OWN, $this->sentCredentials($backup($first)));
        $this->assertSame(self::SHARED, $this->sentCredentials($backup($second)));

        // With no shared key, the server still gets its own key. The other server gets no key.
        $this->putJson('/api/v1/backup-policy', self::POLICY + ['credentials' => []])->assertOk();
        $this->assertSame(self::OWN, $this->sentCredentials($backup($first)));
        $this->assertSame([], $this->sentCredentials($backup($second)));
        $this->getJson('/api/v1/account')->assertOk()->assertJsonPath('backups.available', false);
        // When each server with websites has its own key, the panel can make backups with no shared key.
        $this->putJson("/api/v1/backup-policy/servers/{$two->id}/credentials", ['credentials' => ['AWS_ACCESS_KEY_ID' => 'AKIAWEB2', 'AWS_SECRET_ACCESS_KEY' => 'web-2-secret']])->assertOk();
        $this->getJson('/api/v1/account')->assertOk()->assertJsonPath('backups.available', true);

        // Without its key, a server uses the shared key again.
        $this->putJson('/api/v1/backup-policy', self::POLICY + ['credentials' => self::SHARED])->assertOk();
        $this->deleteJson($url)->assertOk()->assertJsonPath('servers.0.credentialNames', []);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Removed storage key of server', 'target' => 'web-1']);
        $this->assertSame(self::SHARED, $this->sentCredentials($backup($first)));
    }

    /** F08: only an administrator sets the key of a server, and only for a server that has a repository. */
    public function test_only_an_administrator_sets_the_storage_key_of_a_server(): void
    {
        $web = $this->server(['name' => 'web-1']);
        $database = $this->server(['name' => 'db-1', 'roles' => ['database']]);
        $this->actingWith($this->user());
        $this->putJson("/api/v1/backup-policy/servers/{$database->id}/credentials", ['credentials' => self::OWN])->assertNotFound();
        $this->deleteJson("/api/v1/backup-policy/servers/{$database->id}/credentials")->assertNotFound();
        $this->putJson("/api/v1/backup-policy/servers/{$web->id}/credentials", ['credentials' => self::OWN])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Reseller, $this->customer()));
        $this->putJson("/api/v1/backup-policy/servers/{$web->id}/credentials", ['credentials' => self::OWN])->assertForbidden();
        $this->deleteJson("/api/v1/backup-policy/servers/{$web->id}/credentials")->assertForbidden();
        // A reseller does not see the servers.
        $this->getJson('/api/v1/backup-policy')->assertOk()->assertJsonMissingPath('servers')->assertJsonMissingPath('credentialNames');
    }
}
