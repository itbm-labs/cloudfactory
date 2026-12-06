<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\TeamRole;
use App\Http\Controllers\Api\AuthController;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\User;
use App\Models\Website;
use App\Services\Notifications\Notifier;
use Tests\TestCase;

/**
 * Team roles: a collaborator or a viewer of a website owner with a list of websites
 * (EnsureWebsiteList, docs/security.md#team-roles).
 */
class WebsiteListTest extends TestCase
{
    private Customer $customer;

    private Website $mine;

    private Website $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = $this->customer();
        $server = $this->server();
        $image = $this->image();
        $this->mine = $this->website($this->customer, $server, $image, 'shop.example');
        $this->other = $this->website($this->customer, $server, $image, 'blog.example');
    }

    /** A collaborator with a list of one website, signed in with a session. */
    private function freelancer(): User
    {
        $user = $this->user(Role::Owner, $this->customer);
        $user->forceFill(['team_role' => TeamRole::Collaborator, 'limited_websites' => true])->save();
        $user->websites()->sync([$this->mine->id]);

        return $user;
    }

    public function test_a_manager_gives_a_freelancer_one_website(): void
    {
        $manager = $this->actingWith($this->user(Role::Owner, $this->customer));

        $this->postJson('/api/v1/team', ['name' => 'Free Lancer', 'email' => 'free@lancer.example', 'teamRole' => 'collaborator', 'websiteIds' => [strtoupper($this->mine->id)]])->assertCreated()
            ->assertJsonPath('websiteIds', [$this->mine->id]);
        $member = User::where('email', 'free@lancer.example')->firstOrFail();
        $this->assertTrue($member->limited_websites);
        $this->assertSame(['backups:read', 'backups:write', 'databases:read', 'databases:write', 'tokens:read', 'tokens:write', 'websites:read', 'websites:write'], $this->sorted($member->sessionScopes()));
        $lists = collect($this->getJson('/api/v1/team')->assertOk()->json('data'))->pluck('websiteIds', 'email');
        $this->assertSame([$this->mine->id], $lists['free@lancer.example']);
        $this->assertNull($lists[$manager->email]);
    }

    public function test_only_a_collaborator_or_a_viewer_of_an_owner_has_a_list_of_its_own_websites(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customer));
        $foreign = $this->website($this->customer(), $this->server(), $this->image(), 'foreign.example');
        $body = ['name' => 'X', 'email' => 'x@example.com'];

        $this->postJson('/api/v1/team', $body + ['teamRole' => 'manager', 'websiteIds' => [$this->mine->id]])->assertJsonValidationErrors('websiteIds');
        $this->postJson('/api/v1/team', $body + ['teamRole' => 'viewer', 'websiteIds' => [$foreign->id]])->assertJsonValidationErrors('websiteIds');
        $this->assertDatabaseMissing('users', ['email' => 'x@example.com']);

        $reseller = $this->customer(null, ['role' => 'reseller']);
        $this->actingWith($this->user(Role::Reseller, $reseller));
        $this->postJson('/api/v1/team', $body + ['teamRole' => 'viewer', 'websiteIds' => []])->assertJsonValidationErrors('websiteIds');
    }

    public function test_a_member_with_a_list_sees_and_changes_only_those_websites(): void
    {
        $token = AuthController::sessionToken($this->freelancer())->plainTextToken;
        $api = fn () => $this->withToken($token);

        $api()->getJson('/api/v1/websites')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->mine->id);
        $api()->getJson("/api/v1/websites/{$this->mine->id}")->assertOk();
        $api()->getJson("/api/v1/websites/{$this->other->id}")->assertNotFound();
        $api()->getJson("/api/v1/websites/{$this->other->id}/databases")->assertNotFound();
        $api()->getJson('/api/v1/me')->assertOk();
        $api()->getJson('/api/v1/tokens')->assertOk();
        // The routes of the account are closed, also when the scopes would let them pass.
        $api()->postJson('/api/v1/websites', [])->assertForbidden();
        $api()->getJson('/api/v1/account')->assertForbidden();
        $api()->getJson('/api/v1/team')->assertForbidden();
        $api()->getJson('/api/v1/networks')->assertForbidden();
        $api()->getJson('/api/v1/certificates')->assertForbidden();
        $api()->deleteJson('/api/v1/database-servers/01abc')->assertForbidden();
        $api()->putJson('/api/v1/usage-alerts/settings', [])->assertForbidden()
            ->assertJsonPath('message', 'Your access is limited to some websites of the account. Ask a manager of the account for more access.');
    }

    public function test_the_member_cannot_add_websites_but_chooses_its_emails(): void
    {
        $token = AuthController::sessionToken($this->freelancer())->plainTextToken;
        $api = fn () => $this->withToken($token);
        $message = 'Your access is limited to some websites of the account, so you cannot add websites. Ask a manager of the account.';

        $api()->postJson("/api/v1/websites/{$this->mine->id}/staging", ['name' => 'staging.shop.example'])->assertForbidden()->assertJsonPath('message', $message);
        $api()->postJson("/api/v1/websites/{$this->mine->id}/previews", [])->assertForbidden()->assertJsonPath('message', $message);
        $api()->putJson("/api/v1/websites/{$this->mine->id}/previews", ['enabled' => true])->assertForbidden();
        $api()->getJson("/api/v1/websites/{$this->mine->id}/previews")->assertOk();
        $api()->getJson('/api/v1/plans')->assertForbidden();

        // The own email settings need no scope "notifications".
        $api()->getJson('/api/v1/me/notification-preferences')->assertOk();
        $api()->putJson('/api/v1/me/notification-preferences', ['events' => ['job.failed' => false]])->assertOk();
        $api()->getJson('/api/v1/notifications')->assertForbidden();
    }

    public function test_an_api_token_of_the_member_has_the_same_limit(): void
    {
        $member = $this->freelancer();
        $token = $member->createToken('Script', ['*'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/websites')->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($token)->getJson('/api/v1/dns-zones')->assertForbidden();
    }

    public function test_the_member_sees_only_the_jobs_of_its_websites(): void
    {
        $job = fn (Website $w) => AgentJob::create(['action' => AgentAction::CreateWebsite, 'state' => JobState::Succeeded, 'title' => "Create {$w->name}", 'steps' => [], 'website_id' => $w->id, 'customer_id' => $w->customer_id, 'server_id' => $w->server_id, 'payload' => []]);
        $own = $job($this->mine);
        $hidden = $job($this->other);
        $this->actingWith($this->freelancer());

        $this->getJson('/api/v1/jobs')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
        $this->getJson("/api/v1/jobs/{$hidden->id}")->assertNotFound();
    }

    public function test_an_empty_list_shows_no_website(): void
    {
        $member = $this->freelancer();
        $this->mine->delete();
        $this->actingWith($member->fresh());

        $this->getJson('/api/v1/websites')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_new_list_signs_out_only_when_the_scopes_change(): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customer));
        $member = $this->freelancer();
        $member->createToken('Script', ['websites:read']);

        $this->patchJson("/api/v1/team/{$member->id}", ['websiteIds' => [$this->mine->id, $this->other->id]])->assertOk()
            ->assertJsonPath('websiteIds', $this->sorted([$this->mine->id, $this->other->id]));
        $this->assertSame(1, $member->tokens()->count());
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed websites of team member', 'target' => $member->email]);

        $this->patchJson("/api/v1/team/{$member->id}", ['websiteIds' => null])->assertOk()->assertJsonPath('websiteIds', null);
        $this->assertSame(0, $member->tokens()->count());
        $this->assertFalse($member->fresh()->limited_websites);
        $this->assertContains('dns:read', $member->fresh()->sessionScopes());
    }

    public function test_the_member_gets_only_the_emails_about_its_websites(): void
    {
        $member = $this->freelancer();
        $manager = $this->user(Role::Owner, $this->customer);

        $this->assertEqualsCanonicalizing([$member->id, $manager->id], Notifier::usersOf($this->customer, website: $this->mine)->pluck('id')->all());
        $this->assertSame([$manager->id], Notifier::usersOf($this->customer, website: $this->other)->pluck('id')->all());
        $this->assertSame([$manager->id], Notifier::usersOf($this->customer)->pluck('id')->all());
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
