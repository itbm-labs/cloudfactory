<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\TeamRole;
use App\Http\Controllers\Api\AuthController;
use App\Models\User;
use App\Services\Totp;
use Tests\TestCase;

/** The team of an account and the team roles of its members (docs/security.md#team-roles). */
class TeamTest extends TestCase
{
    public function test_a_manager_of_a_website_owner_adds_a_collaborator(): void
    {
        $customer = $this->customer();
        $manager = $this->actingWith($this->user(Role::Owner, $customer));
        $this->user(Role::Owner, $this->customer());

        $this->getJson('/api/v1/team')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $manager->id)
            ->assertJsonPath('roles.*.value', ['manager', 'collaborator', 'viewer']);
        $this->postJson('/api/v1/team', ['name' => 'Dev', 'email' => 'Dev@Example.com', 'teamRole' => 'collaborator'])->assertCreated()
            ->assertJsonPath('role', 'owner')
            ->assertJsonPath('teamRole', 'collaborator')
            ->assertJsonPath('customerId', $customer->id)
            ->assertJsonStructure(['temporaryPassword']);

        $member = User::where('email', 'dev@example.com')->firstOrFail();
        $this->assertSame(TeamRole::Collaborator, $member->team_role);
        $this->assertTrue((bool) $member->must_change_password);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Added team member', 'target' => 'dev@example.com (Collaborator)']);
        // A website owner has no operators.
        $this->postJson('/api/v1/team', ['name' => 'Ops', 'email' => 'ops@example.com', 'teamRole' => 'operator'])->assertJsonValidationErrors('teamRole');
    }

    public function test_only_a_manager_changes_the_team(): void
    {
        $customer = $this->customer();
        $viewer = $this->user(Role::Owner, $customer);
        $viewer->update(['team_role' => TeamRole::Viewer]);
        $other = $this->user(Role::Owner, $customer);
        $token = AuthController::sessionToken($viewer)->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/team')->assertOk()->assertJsonCount(2, 'data');
        $this->withToken($token)->postJson('/api/v1/team', ['name' => 'Dev', 'email' => 'dev@example.com', 'teamRole' => 'viewer'])->assertForbidden();
        $this->withToken($token)->patchJson("/api/v1/team/{$other->id}", ['teamRole' => 'viewer'])->assertForbidden();
        $this->withToken($token)->deleteJson("/api/v1/team/{$other->id}")->assertForbidden();
    }

    public function test_a_member_cannot_give_a_role_with_scopes_that_the_token_does_not_have(): void
    {
        $customer = $this->customer();
        $this->actingWith($this->user(Role::Owner, $customer), ['team:read', 'team:write', 'websites:read']);

        $this->postJson('/api/v1/team', ['name' => 'Dev', 'email' => 'dev@example.com', 'teamRole' => 'manager'])->assertForbidden()
            ->assertJsonPath('message', 'Only a user with all the scopes of the role Manager can give or change it.');
        $this->assertDatabaseMissing('users', ['email' => 'dev@example.com']);
    }

    public function test_a_new_role_signs_the_member_out(): void
    {
        $customer = $this->customer();
        $this->actingWith($this->user(Role::Owner, $customer));
        $member = $this->user(Role::Owner, $customer);
        AuthController::sessionToken($member);
        $member->createToken('Script', ['websites:read']);

        $this->patchJson("/api/v1/team/{$member->id}", ['teamRole' => 'viewer'])->assertOk()->assertJsonPath('teamRole', 'viewer');
        $this->assertSame(0, $member->tokens()->count());
        $this->assertSame(TeamRole::Viewer, $member->fresh()->team_role);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed team role', 'target' => "{$member->email} (Viewer)"]);
    }

    public function test_the_account_keeps_a_manager_and_a_member_cannot_change_itself(): void
    {
        $customer = $this->customer();
        $self = $this->user(Role::Owner, $customer);
        $manager = $this->user(Role::Owner, $customer);
        // The user is a viewer with a token that has all scopes, for example a token from before
        // the team roles. The last manager stays.
        $self->update(['team_role' => TeamRole::Viewer]);
        $this->actingWith($self);

        $this->patchJson("/api/v1/team/{$manager->id}", ['teamRole' => 'viewer'])->assertStatus(409);
        $this->deleteJson("/api/v1/team/{$manager->id}")->assertStatus(409);
        $this->patchJson("/api/v1/team/{$self->id}", ['teamRole' => 'manager'])->assertForbidden();
        $this->deleteJson("/api/v1/team/{$self->id}")->assertForbidden();
        $this->assertSame(TeamRole::Manager, $manager->fresh()->team_role);
    }

    public function test_a_member_of_a_different_account_is_not_found(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customer()));
        $other = $this->user(Role::Owner, $this->customer());
        $admin = $this->user();

        $this->patchJson("/api/v1/team/{$other->id}", ['teamRole' => 'viewer'])->assertNotFound();
        $this->deleteJson("/api/v1/team/{$admin->id}")->assertNotFound();
    }

    public function test_a_change_to_the_administrators_needs_a_session_and_the_identity(): void
    {
        $admin = $this->user();
        $secret = $this->totp($admin);
        $body = ['name' => 'Jo', 'email' => 'jo@panel.example', 'teamRole' => 'support'];

        $api = $admin->createToken('CI', ['*'], now()->addDay())->plainTextToken;
        $this->withToken($api)->postJson('/api/v1/team', $body)->assertForbidden();
        $this->app['auth']->forgetGuards();

        $session = AuthController::sessionToken($admin)->plainTextToken;
        $this->withToken($session)->postJson('/api/v1/team', $body)->assertJsonValidationErrors('password');
        $id = $this->withToken($session)->postJson('/api/v1/team', $body + ['password' => 'password', 'totp' => Totp::code($secret)])->assertCreated()
            ->assertJsonPath('role', 'administrator')
            ->assertJsonPath('teamRole', 'support')
            ->json('id');
        $this->assertDatabaseHas('audit_entries', ['action' => 'Created administrator', 'target' => 'jo@panel.example (Support)']);
        // The new administrator gets no security notice about its own account.
        $this->app['auth']->forgetGuards();
        $this->withToken(AuthController::sessionToken(User::findOrFail($id))->plainTextToken)->getJson('/api/v1/me')->assertOk()->assertJsonPath('securityNotices', []);

        // A code works one time only. The test lets the same code work again.
        User::whereKey($admin->id)->update(['totp_last_step' => null]);
        $this->app['auth']->forgetGuards();
        $this->withToken($session)->patchJson("/api/v1/team/{$id}", ['teamRole' => 'operator', 'password' => 'password', 'totp' => Totp::code($secret)])->assertOk();
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed role of administrator', 'target' => 'jo@panel.example (Operator)']);
    }

    public function test_support_staff_change_the_users_of_customers_but_not_the_administrators(): void
    {
        $admin = $this->user();
        $support = $this->user();
        $support->update(['team_role' => TeamRole::Support]);
        $this->totp($support);
        $token = AuthController::sessionToken($support)->plainTextToken;
        $customer = $this->customer();

        $this->withToken($token)->postJson('/api/v1/users', ['name' => 'Owner', 'email' => 'owner@shop.example', 'customerId' => $customer->id])->assertCreated();
        $this->withToken($token)->postJson('/api/v1/users', ['name' => 'Admin', 'email' => 'admin2@panel.example', 'customerId' => null, 'password' => 'password'])->assertForbidden()
            ->assertJsonPath('message', 'Only a manager can change administrators.');
        $this->withToken($token)->deleteJson("/api/v1/users/{$admin->id}", ['password' => 'password'])->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/team')->assertForbidden();
    }
}
