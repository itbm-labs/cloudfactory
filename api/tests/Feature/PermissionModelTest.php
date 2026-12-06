<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\TeamRole;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\PlanController;
use App\Models\AccessToken;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Team roles: the scopes of a sign-in session come from the team role of the user, and only a
 * token of the kind "session" is a sign-in session (docs/security.md#team-roles).
 */
class PermissionModelTest extends TestCase
{
    private function signIn(User $user): string
    {
        $user->forceFill(['password' => Hash::make('a long password 1')])->save();

        return $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'a long password 1'])->assertOk()->json('token');
    }

    public function test_a_manager_signs_in_with_all_scopes_and_the_kind_session(): void
    {
        $user = $this->user();
        $token = $this->signIn($user);

        $stored = AccessToken::findToken($token);
        $this->assertSame(AccessToken::SESSION, $stored->kind);
        $this->assertSame(config('cloudfactory.scopes'), $stored->abilities);
        $this->withToken($token)->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('teamRole', 'manager')
            ->assertJsonPath('scopes', config('cloudfactory.scopes'));
    }

    public function test_a_viewer_reads_and_changes_nothing(): void
    {
        $plan = $this->plan();
        $user = $this->user();
        $user->update(['team_role' => TeamRole::Viewer]);
        // An administrator needs TOTP in a sign-in session (EnsureActive).
        $this->totp($user);
        $token = AuthController::sessionToken($user)->plainTextToken;

        $scopes = $this->withToken($token)->getJson('/api/v1/me')->assertOk()->json('scopes');
        $this->assertContains('servers:read', $scopes);
        $this->assertNotContains('servers:write', $scopes);
        $this->assertNotContains('exports:read', $scopes);
        $this->withToken($token)->getJson('/api/v1/plans')->assertOk();
        $this->withToken($token)->patchJson("/api/v1/plans/{$plan->id}", PlanController::present($plan))->assertForbidden();
        $this->withToken($token)->putJson('/api/v1/backup-policy', [])->assertForbidden();
    }

    public function test_the_settings_of_the_panel_need_the_platform_scope(): void
    {
        $plan = $this->plan();
        $this->actingWith($this->user(), ['customers:read', 'customers:write', 'backups:read', 'backups:write']);

        $this->patchJson("/api/v1/plans/{$plan->id}", PlanController::present($plan))->assertForbidden()
            ->assertJsonPath('message', 'The token does not have the platform:write scope.');
        $this->getJson('/api/v1/brand/default')->assertForbidden();
        $this->getJson('/api/v1/identity-providers')->assertForbidden();
        $this->getJson('/api/v1/dns-secondaries')->assertForbidden();
    }

    public function test_a_get_that_shows_a_secret_needs_the_write_scope(): void
    {
        $this->actingWith($this->user(), ['backups:read', 'platform:read']);
        $this->getJson('/api/v1/backup-policy/repository-password')->assertForbidden()
            ->assertJsonPath('message', 'The token does not have the platform:write scope.');
    }

    public function test_an_api_token_with_all_scopes_is_not_a_sign_in_session(): void
    {
        $user = $this->user();
        $token = $user->createToken('Script', ['*'])->plainTextToken;

        $this->withToken($token)->putJson('/api/v1/me/password', ['currentPassword' => 'password', 'password' => 'a new long password 2', 'password_confirmation' => 'a new long password 2'])
            ->assertForbidden();
        $this->assertSame(AccessToken::API, AccessToken::findToken($token)->kind);
    }

    public function test_a_session_token_has_the_scopes_of_the_team_role(): void
    {
        $user = $this->user(Role::Owner, $this->customer());
        $user->update(['team_role' => TeamRole::Collaborator]);

        $abilities = AuthController::sessionToken($user)->accessToken->abilities;
        $this->assertContains('websites:write', $abilities);
        $this->assertContains('dns:read', $abilities);
        $this->assertNotContains('dns:write', $abilities);
        $this->assertNotContains('users:read', $abilities);
        $this->assertNotContains('team:write', $abilities);
    }

    public function test_each_kind_of_account_has_its_own_team_roles(): void
    {
        $this->assertSame([TeamRole::Manager, TeamRole::Support, TeamRole::Operator, TeamRole::Viewer], TeamRole::for(Role::Administrator));
        $this->assertSame([TeamRole::Manager, TeamRole::Support, TeamRole::Viewer], TeamRole::for(Role::Reseller));
        $this->assertSame([TeamRole::Manager, TeamRole::Collaborator, TeamRole::Viewer], TeamRole::for(Role::Owner));
        $this->assertFalse(TeamRole::Operator->allowedFor(Role::Owner));

        // Support staff help the customers, but do not change the panel, the staff or the plugins.
        $support = TeamRole::Support->scopes(Role::Administrator);
        foreach (['customers:write', 'websites:write', 'users:write', 'servers:read'] as $scope) {
            $this->assertContains($scope, $support);
        }
        foreach (['platform:read', 'platform:write', 'team:write', 'plugins:write', 'servers:write', 'exports:read'] as $scope) {
            $this->assertNotContains($scope, $support);
        }
        // Each role has only scopes that the panel has.
        foreach (TeamRole::cases() as $role) {
            $this->assertSame([], array_diff($role->scopes(Role::Administrator), config('cloudfactory.scopes')));
        }
    }
}
