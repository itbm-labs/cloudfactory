<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Controllers\Api\AuthController;
use App\Models\AccessToken;
use App\Models\Setting;
use App\Models\User;
use App\Services\Certificates\Certificates;
use App\Services\Dns\Zones;
use App\Services\DomainPolicy;
use App\Services\SecurityPolicy;
use App\Services\Totp;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Session controls: the sessions of a user and the security policy of the panel (docs/security.md#session-controls). */
class SessionControlsTest extends TestCase
{
    private function signIn(User $user, string $ip = '127.0.0.1'): string
    {
        $user->forceFill(['password' => Hash::make('a long password 1')])->save();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->withHeader('User-Agent', 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0')
            ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'a long password 1'])->assertOk()->json('token');
    }

    public function test_a_user_lists_its_sessions_and_signs_them_out(): void
    {
        $user = $this->user(Role::Owner, $this->customer());
        $first = $this->signIn($user, '203.0.113.7');
        $second = $this->signIn($user);
        $user->createToken('Script', ['websites:read']);
        $this->app['auth']->forgetGuards();

        $sessions = $this->withToken($second)->getJson('/api/v1/me/sessions')->assertOk()->assertJsonCount(2, 'data')->json('data');
        $other = collect($sessions)->firstWhere('current', false);
        $this->assertSame('Firefox on Linux', $other['device']);
        $this->assertSame('203.0.113.7', $other['ip']);
        // The API tokens are not sessions, and the sessions are not API tokens.
        $this->withToken($second)->getJson('/api/v1/tokens')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Script');

        $this->withToken($second)->deleteJson('/api/v1/me/sessions')->assertOk()->assertJsonPath('signedOut', 1);
        $this->assertNull(AccessToken::findToken($first));
        $this->assertNotNull(AccessToken::findToken($second));
        $this->assertSame(1, $user->tokens()->where('kind', AccessToken::API)->count());
        $this->app['auth']->forgetGuards();
        $id = AccessToken::findToken($second)->id;
        $this->withToken($second)->deleteJson("/api/v1/me/sessions/{$id}")->assertNoContent();
        $this->assertNull(AccessToken::findToken($second));
    }

    public function test_a_manager_signs_out_a_member(): void
    {
        $customer = $this->customer();
        $member = $this->user(Role::Owner, $customer);
        AuthController::sessionToken($member);
        $member->createToken('Script', ['websites:read']);
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->postJson("/api/v1/team/{$member->id}/sign-out")->assertOk()->assertJsonPath('signedOut', 1);
        $this->assertSame(0, $member->tokens()->where('kind', AccessToken::SESSION)->count());
        $this->assertSame(1, $member->tokens()->count());
        $this->assertDatabaseHas('audit_entries', ['action' => 'Signed out team member', 'target' => $member->email]);
    }

    public function test_the_list_of_administrator_networks_must_allow_the_own_address(): void
    {
        $admin = $this->user();
        $secret = $this->totp($admin);
        $session = AuthController::sessionToken($admin)->plainTextToken;

        $this->withToken($session)->putJson('/api/v1/security-policy', ['administratorNetworks' => ['203.0.113.0/24']])
            ->assertJsonValidationErrors('administratorNetworks');
        $this->withToken($session)->putJson('/api/v1/security-policy', ['administratorNetworks' => ['127.0.0.1', 'not a network']])
            ->assertJsonValidationErrors('administratorNetworks.1');
        $this->withToken($session)->putJson('/api/v1/security-policy', ['administratorNetworks' => ['127.0.0.0/8', '2001:db8::/32'], 'password' => 'password', 'totp' => Totp::code($secret)])
            ->assertOk()->assertJsonPath('administratorNetworks', ['127.0.0.0/8', '2001:db8::/32'])->assertJsonPath('yourAddress', '127.0.0.1');
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed administrator networks']);
    }

    public function test_an_api_token_cannot_change_the_administrator_networks(): void
    {
        $this->actingWith($this->user());

        $this->putJson('/api/v1/security-policy', ['administratorNetworks' => ['127.0.0.1']])->assertForbidden();
        $this->putJson('/api/v1/security-policy', ['blockedDomains' => ['PayPal.com.', 'paypal.com', 'bank.example']])->assertOk()
            ->assertJsonPath('blockedDomains', ['bank.example', 'paypal.com']);
        $this->putJson('/api/v1/security-policy', ['blockedDomains' => ['not a domain']])->assertJsonValidationErrors('blockedDomains.0');
    }

    public function test_an_administrator_uses_the_panel_only_from_an_allowed_network(): void
    {
        Setting::put(SecurityPolicy::NETWORKS, ['198.51.100.0/24']);
        $admin = $this->user();
        $owner = $this->user(Role::Owner, $this->customer());
        $admin->forceFill(['password' => Hash::make('a long password 1')])->save();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->postJson('/api/v1/auth/login', ['email' => $admin->email, 'password' => 'a long password 1'])->assertForbidden()
            ->assertJsonPath('message', AuthController::NETWORK_REFUSED);
        $this->assertSame(0, $admin->tokens()->count());
        $this->assertDatabaseHas('audit_entries', ['action' => 'Refused administrator sign-in from a network that is not allowed']);
        $this->signIn($admin, '198.51.100.20');

        // An API token of an administrator has the same rule. Other users have no rule.
        $token = $admin->createToken('CI', ['*'])->plainTextToken;
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withToken($token)->getJson('/api/v1/me')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])->withToken($token)->getJson('/api/v1/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->signIn($owner, '203.0.113.9');
    }

    public function test_the_unlock_command_lets_an_address_in(): void
    {
        Setting::put(SecurityPolicy::NETWORKS, ['198.51.100.0/24']);

        $this->artisan('cloudfactory:unlock', ['email' => 'admin@example.com', '--address' => '203.0.113.9'])->assertSuccessful();
        $this->assertSame(['198.51.100.0/24', '203.0.113.9'], SecurityPolicy::networks());
    }

    public function test_no_customer_can_use_a_blocked_domain_name(): void
    {
        Setting::put(SecurityPolicy::BLOCKED_DOMAINS, ['bank.example']);
        $policy = app(DomainPolicy::class);

        $this->assertTrue($policy->isReserved('bank.example'));
        $this->assertTrue($policy->isReserved('login.bank.example'));
        $this->assertFalse($policy->isReserved('mybank.example'));
        // The certificates that customers have now stay: the list is not for the certificates.
        $this->assertNotContains('bank.example', app(Certificates::class)->reserved());
        // The rule is also for the administrators.
        $website = $this->website($this->customer(), $this->server(), $this->image());
        $this->actingWith($this->user());
        $this->postJson("/api/v1/websites/{$website->id}/domains", ['name' => 'login.bank.example', 'kind' => 'alias'])
            ->assertJsonValidationErrors(['name' => 'This name is blocked. Ask your provider.']);
    }

    public function test_nobody_makes_a_dns_zone_for_a_blocked_domain_name(): void
    {
        Setting::put(SecurityPolicy::BLOCKED_DOMAINS, ['login.bank.example']);
        $zones = app(Zones::class);
        $admin = $this->user();
        $customer = $this->customer();

        foreach (['login.bank.example', 'www.login.bank.example'] as $name) {
            try {
                $zones->checkName($name, $customer, $admin);
                $this->fail("The zone {$name} is not blocked.");
            } catch (ValidationException $e) {
                $this->assertSame('This name is blocked. Ask your provider.', $e->errors()['name'][0]);
            }
        }
        // A zone above a blocked name stays possible, as for a website domain.
        $this->assertNull($zones->checkName('bank.example', $customer, $admin));
    }

    public function test_an_incorrect_domain_name_saves_no_administrator_network(): void
    {
        $admin = $this->user();
        $secret = $this->totp($admin);
        $session = AuthController::sessionToken($admin)->plainTextToken;

        $this->withToken($session)->putJson('/api/v1/security-policy', ['administratorNetworks' => ['127.0.0.1'], 'blockedDomains' => ['not a domain'], 'password' => 'password', 'totp' => Totp::code($secret)])
            ->assertJsonValidationErrors('blockedDomains.0');
        $this->assertSame([], SecurityPolicy::networks());
    }
}
