<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Tests\TestCase;

/**
 * The theme and the language of the web panel. Each user chooses its own. The brand gives the
 * defaults: the default brand of the administrator, or the brand of the reseller.
 */
class InterfacePreferencesTest extends TestCase
{
    /** A sign-in session of the user. A website owner needs no TOTP. */
    private function signIn(User $user): string
    {
        return $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk()->json('token');
    }

    public function test_a_user_chooses_a_theme_and_a_language(): void
    {
        $user = $this->user(Role::Owner, $this->customer());
        $token = $this->signIn($user);
        $auth = fn () => $this->withToken($token);

        // A new user has no choice: the web panel uses the defaults of the brand.
        $auth()->getJson('/api/v1/me')->assertOk()->assertJsonPath('interface', ['theme' => null, 'locale' => null]);

        $auth()->patchJson('/api/v1/me/interface', ['theme' => 'dark', 'locale' => 'de'])->assertOk()
            ->assertExactJson(['theme' => 'dark', 'locale' => 'de']);
        $auth()->getJson('/api/v1/me')->assertJsonPath('interface', ['theme' => 'dark', 'locale' => 'de']);

        // A field that the request does not have stays the same.
        $auth()->patchJson('/api/v1/me/interface', ['theme' => 'light'])->assertOk()->assertExactJson(['theme' => 'light', 'locale' => 'de']);
        // A null value removes the choice.
        $auth()->patchJson('/api/v1/me/interface', ['locale' => null])->assertOk()->assertExactJson(['theme' => 'light', 'locale' => null]);
        $this->assertSame(['light', null], [$user->fresh()->theme, $user->fresh()->locale]);

        // The choice of one user does not change the other users.
        $other = $this->user(Role::Owner, $user->customer);
        $this->assertNull($other->fresh()->theme);
    }

    public function test_the_panel_accepts_only_its_themes_and_languages(): void
    {
        $token = $this->signIn($this->user(Role::Owner, $this->customer()));

        $this->withToken($token)->patchJson('/api/v1/me/interface', ['theme' => 'blue'])
            ->assertJsonValidationErrors(['theme' => 'Select system, light or dark.']);
        $this->withToken($token)->patchJson('/api/v1/me/interface', ['locale' => 'xx'])
            ->assertJsonValidationErrors(['locale' => 'Select a language of the panel: de, en.']);
        $this->withToken($token)->patchJson('/api/v1/me/interface', ['theme' => ['dark']])->assertJsonValidationErrors('theme');
    }

    /** An API token reads the choices, but only a sign-in session changes them. */
    public function test_an_api_token_cannot_change_the_choices(): void
    {
        $user = $this->user(Role::Owner, $this->customer());
        $token = $user->createToken('Terraform', config('cloudfactory.scopes'), now()->addDay())->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('interface.theme', null);
        $this->withToken($token)->patchJson('/api/v1/me/interface', ['theme' => 'dark'])->assertForbidden();
        $this->assertNull($user->fresh()->theme);
        $this->app['auth']->forgetGuards();
        $this->withoutToken()->patchJson('/api/v1/me/interface', ['theme' => 'dark'])->assertUnauthorized();
    }

    /**
     * The administrator sets the defaults in the default brand. The sign-in page gets them too,
     * so that the page has the theme and the language of the brand before the sign-in.
     */
    public function test_the_default_brand_gives_the_default_theme_and_language(): void
    {
        $this->getJson('/api/v1/brand')->assertOk()->assertJsonPath('theme', 'system')->assertJsonPath('locale', null);

        $this->actingWith($this->user());
        $this->getJson('/api/v1/brand/default')->assertJsonPath('theme', 'system')->assertJsonPath('locale', null);
        $this->putJson('/api/v1/brand/default', ['theme' => 'dark', 'locale' => 'en'])->assertOk()
            ->assertJsonPath('theme', 'dark')->assertJsonPath('locale', 'en');
        $this->putJson('/api/v1/brand/default', ['theme' => 'sepia'])->assertJsonValidationErrors(['theme' => 'Select system, light or dark.']);
        $this->putJson('/api/v1/brand/default', ['locale' => 'fr'])->assertJsonValidationErrors('locale');

        $this->getJson('/api/v1/brand')->assertJsonPath('theme', 'dark')->assertJsonPath('locale', 'en');
        $owner = $this->actingWith($this->user(Role::Owner, $this->customer()));
        $this->getJson('/api/v1/me')->assertJsonPath('brand.theme', 'dark')->assertJsonPath('brand.locale', 'en')
            ->assertJsonPath('interface', ['theme' => null, 'locale' => null]);

        // A null value gives the built-in default again.
        $this->actingWith($this->user());
        $this->putJson('/api/v1/brand/default', ['theme' => null, 'locale' => null])->assertOk()
            ->assertJsonPath('theme', 'system')->assertJsonPath('locale', null);
        $this->assertNull($owner->fresh()->theme);
    }

    /**
     * A reseller sets the defaults of its own brand. Its customers get them, and never the
     * defaults of the default brand of the administrator.
     */
    public function test_a_reseller_sets_the_defaults_of_its_brand(): void
    {
        $this->actingWith($this->user());
        $this->putJson('/api/v1/brand/default', ['theme' => 'light', 'locale' => 'en'])->assertOk();
        $reseller = $this->customer(attributes: ['role' => 'reseller', 'name' => 'Agency Ltd', 'email' => 'ops@agency.example']);
        $owner = $this->customer(attributes: ['reseller_id' => $reseller->id]);

        $this->actingWith($this->user(Role::Owner, $owner));
        $this->getJson('/api/v1/me')->assertJsonPath('brand.theme', 'system')->assertJsonPath('brand.locale', null);

        $this->actingWith($this->user(Role::Reseller, $reseller));
        $this->patchJson("/api/v1/customers/{$reseller->id}", ['branding' => ['theme' => 'dark', 'locale' => 'en']])->assertOk()
            ->assertJsonPath('branding.theme', 'dark')->assertJsonPath('branding.locale', 'en');
        $this->patchJson("/api/v1/customers/{$reseller->id}", ['branding' => ['theme' => 'night']])
            ->assertJsonValidationErrors(['branding.theme' => 'Select system, light or dark.']);

        $this->actingWith($this->user(Role::Owner, $owner));
        $this->getJson('/api/v1/me')->assertJsonPath('brand.theme', 'dark')->assertJsonPath('brand.locale', 'en');

        // A null value removes the field.
        $this->actingWith($this->user(Role::Reseller, $reseller));
        $this->patchJson("/api/v1/customers/{$reseller->id}", ['branding' => ['theme' => null]])->assertOk()->assertJsonMissingPath('branding.theme');
        $this->getJson('/api/v1/me')->assertJsonPath('brand.theme', 'system')->assertJsonPath('brand.locale', 'en');
    }
}
