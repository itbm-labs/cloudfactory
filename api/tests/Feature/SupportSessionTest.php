<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\TeamRole;
use App\Http\Controllers\Api\AuthController;
use App\Models\AccessToken;
use App\Models\AuditEntry;
use App\Models\Customer;
use App\Models\NotificationDelivery;
use App\Models\Setting;
use App\Models\User;
use App\Services\SecurityPolicy;
use App\Services\Totp;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Sign in as a customer: support sessions (docs/security.md#support-sessions). */
class SupportSessionTest extends TestCase
{
    private const REASON = 'The customer asked why the contact form sends no email.';

    /** A staff member with TOTP, signed in with a session. */
    private function staff(Role $role = Role::Administrator, ?Customer $customer = null): array
    {
        $staff = $this->user($role, $customer);
        $secret = $this->totp($staff);

        return [$staff, AuthController::sessionToken($staff)->plainTextToken, $secret];
    }

    private function start(string $session, User $target, string $secret, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($session)->postJson("/api/v1/users/{$target->id}/support-session", $body + ['reason' => self::REASON, 'password' => 'password', 'totp' => Totp::code($secret)]);
    }

    public function test_an_administrator_signs_in_as_a_user_of_a_customer(): void
    {
        $customer = $this->customer();
        $owner = $this->user(Role::Owner, $customer);
        [$admin, $session, $secret] = $this->staff();

        $response = $this->start($session, $owner, $secret)->assertCreated();
        $token = $response->json('token');
        $this->assertEqualsWithDelta(now()->addHour()->timestamp, strtotime($response->json('expiresAt')), 5);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Started support session', 'target' => "{$owner->email}: ".self::REASON, 'customer_id' => $customer->id, 'user_id' => $admin->id]);
        $email = NotificationDelivery::where('event', 'signin.support')->sole();
        $this->assertSame($owner->email, $email->recipient);
        $this->assertStringContainsString('Reason: '.self::REASON, $email->body);

        // The panel shows what the owner sees, with a banner.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('email', $owner->email)->assertJsonPath('role', 'owner')
            ->assertJsonPath('supportSession.by', $admin->name);
        $this->assertNotContains('tokens:write', AccessToken::findToken($token)->abilities);

        // The changes of the session have the staff member. The customer sees "Administrator".
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertNull(AccessToken::findToken($token));
        $ended = AuditEntry::where('action', 'Ended support session')->sole();
        $this->assertSame([$admin->id, $customer->id], [$ended->user_id, $ended->customer_id]);
        $this->assertSame("{$admin->name} (support session as {$owner->email})", $ended->actor);
        $this->app['auth']->forgetGuards();
        $this->actingWith($owner);
        $log = collect($this->getJson('/api/v1/audit')->assertOk()->json('data'))->keyBy('action');
        $this->assertSame('Administrator', $log['Ended support session']['actor']);
        $this->assertSame('Administrator', $log['Started support session']['actor']);
    }

    public function test_a_support_session_cannot_change_how_the_user_signs_in(): void
    {
        $owner = $this->user(Role::Owner, $this->customer());
        AuthController::sessionToken($owner);
        [, $session, $secret] = $this->staff();
        $token = $this->start($session, $owner, $secret)->json('token');
        $this->app['auth']->forgetGuards();
        $api = fn () => $this->withToken($token);

        $api()->putJson('/api/v1/me/password', ['currentPassword' => 'password', 'password' => 'a new long password', 'password_confirmation' => 'a new long password'])
            ->assertForbidden()->assertJsonPath('message', 'A support session cannot change how the user signs in.');
        $api()->postJson('/api/v1/me/totp/setup')->assertForbidden();
        $api()->postJson('/api/v1/tokens', ['name' => 'Mine', 'scopes' => ['websites:read'], 'expiresInDays' => 30, 'password' => 'password'])->assertForbidden();
        $api()->deleteJson('/api/v1/me/sessions')->assertForbidden();
        // The user sees the support session, but not the device and the address of the staff.
        $sessions = collect($api()->getJson('/api/v1/me/sessions')->assertOk()->json('data'));
        $support = $sessions->firstWhere('support', true);
        $this->assertSame(['Support session', null, true], [$support['device'], $support['ip'], $support['current']]);
    }

    public function test_the_user_ends_a_support_session(): void
    {
        $owner = $this->user(Role::Owner, $this->customer());
        [, $session, $secret] = $this->staff();
        $token = $this->start($session, $owner, $secret)->json('token');
        $id = AccessToken::findToken($token)->id;
        $this->app['auth']->forgetGuards();

        $own = AuthController::sessionToken($owner)->plainTextToken;
        $this->withToken($own)->deleteJson("/api/v1/me/sessions/{$id}")->assertNoContent();
        $this->assertNull(AccessToken::findToken($token));
        $this->assertDatabaseHas('audit_entries', ['action' => 'Signed out a session', 'target' => 'Support session']);
    }

    public function test_a_manager_who_signs_out_a_member_also_ends_the_support_sessions_as_the_member(): void
    {
        $customer = $this->customer();
        $member = $this->user(Role::Owner, $customer);
        $member->forceFill(['team_role' => TeamRole::Collaborator])->save();
        [, $session, $secret] = $this->staff();
        $token = $this->start($session, $member, $secret)->json('token');
        $this->app['auth']->forgetGuards();

        $this->actingWith($this->user(Role::Owner, $customer));
        $this->postJson("/api/v1/team/{$member->id}/sign-out")->assertOk()->assertJsonPath('signedOut', 1);
        $this->assertNull(AccessToken::findToken($token));
    }

    public function test_nobody_signs_in_as_an_administrator_or_without_a_reason(): void
    {
        $customer = $this->customer();
        $owner = $this->user(Role::Owner, $customer);
        [$admin, $session, $secret] = $this->staff();

        $this->start($session, $this->user(), $secret)->assertForbidden()->assertJsonPath('message', 'Nobody can sign in as an administrator.');
        $this->start($session, $owner, $secret, ['reason' => ''])->assertJsonValidationErrors('reason');
        $this->start($session, $owner, $secret, ['password' => 'wrong'])->assertJsonValidationErrors('password');
        $customer->forceFill(['suspended' => true])->save();
        $this->start($session, $owner, $secret)->assertStatus(409);
        $this->assertSame(0, AccessToken::where('kind', AccessToken::SUPPORT)->count());

        // An API token cannot start a support session, also with all scopes.
        $this->app['auth']->forgetGuards();
        $api = $admin->createToken('CI', ['*'])->plainTextToken;
        $this->withToken($api)->postJson("/api/v1/users/{$owner->id}/support-session", ['reason' => self::REASON, 'password' => 'password'])->assertForbidden();
    }

    public function test_a_reseller_signs_in_only_as_a_user_of_its_customers(): void
    {
        $reseller = $this->customer(null, ['role' => 'reseller', 'email' => 'r@example.com']);
        $own = $this->user(Role::Owner, $this->customer(null, ['reseller_id' => $reseller->id]));
        $foreign = $this->user(Role::Owner, $this->customer());
        [$staff, $session, $secret] = $this->staff(Role::Reseller, $reseller);
        $colleague = $this->user(Role::Reseller, $reseller);

        $this->start($session, $foreign, $secret)->assertNotFound();
        $this->start($session, $colleague, $secret)->assertForbidden();
        $token = $this->start($session, $own, $secret)->assertCreated()->json('token');

        // A sign-out of the staff member everywhere also ends its support sessions.
        $this->app['auth']->forgetGuards();
        $manager = AuthController::sessionToken($colleague)->plainTextToken;
        $colleague->forceFill(['totp_secret' => Totp::generateSecret()])->save();
        $this->withToken($manager)->postJson("/api/v1/team/{$staff->id}/sign-out")->assertOk();
        $this->assertNull(AccessToken::findToken($token));
    }

    public function test_the_support_sessions_end_when_the_staff_member_loses_the_access(): void
    {
        $reseller = $this->customer(null, ['role' => 'reseller', 'email' => 'r@example.com']);
        $own = $this->user(Role::Owner, $this->customer(null, ['reseller_id' => $reseller->id]));
        [$staff, $session, $secret] = $this->staff(Role::Reseller, $reseller);
        $manager = $this->user(Role::Reseller, $reseller);
        $again = function () use ($staff, $own, $secret, &$session): string {
            User::whereKey($staff->id)->update(['totp_last_step' => null]);
            $session = AuthController::sessionToken($staff->fresh())->plainTextToken;

            return $this->start($session, $own, $secret)->assertCreated()->json('token');
        };

        // A manager gives the staff member a different team role.
        $token = $this->start($session, $own, $secret)->json('token');
        $this->app['auth']->forgetGuards();
        $this->actingWith($manager);
        $this->patchJson("/api/v1/team/{$staff->id}", ['teamRole' => 'viewer'])->assertOk();
        $this->assertNull(AccessToken::findToken($token));

        // The team role changes without a sign-out: the session cannot continue.
        $staff->forceFill(['team_role' => TeamRole::Support])->save();
        $token = $again();
        $staff->forceFill(['team_role' => TeamRole::Viewer])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertForbidden()
            ->assertJsonPath('message', 'This support session cannot continue. Go back to your own account.');

        // The staff member signs out the other sessions.
        $staff->forceFill(['team_role' => TeamRole::Support])->save();
        $token = $again();
        $this->app['auth']->forgetGuards();
        $this->withToken($session)->deleteJson('/api/v1/me/sessions')->assertOk();
        $this->assertNull(AccessToken::findToken($token));

        // The staff member sets a new password with the link of a password reset email.
        $token = $again();
        $this->app['auth']->forgetGuards();
        $code = Password::broker()->getRepository()->create($staff->fresh());
        $this->postJson('/api/v1/auth/password-reset/confirm', ['email' => $staff->email, 'token' => $code, 'password' => 'a-new-long-password', 'password_confirmation' => 'a-new-long-password'])
            ->assertNoContent();
        $this->assertNull(AccessToken::findToken($token));
    }

    public function test_the_session_ends_after_an_hour_and_outside_the_administrator_networks(): void
    {
        $owner = $this->user(Role::Owner, $this->customer());
        [, $session, $secret] = $this->staff();
        $token = $this->start($session, $owner, $secret)->json('token');

        Setting::put(SecurityPolicy::NETWORKS, ['198.51.100.0/24']);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertForbidden();
        Setting::put(SecurityPolicy::NETWORKS, []);

        $this->travel(61)->minutes();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    }
}
