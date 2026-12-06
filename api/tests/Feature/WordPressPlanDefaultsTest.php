<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Http\Controllers\Api\PlanController;
use App\Models\AgentJob;
use App\Models\Plan;
use App\Services\JobOutcome;
use App\Services\WordPress;
use Tests\TestCase;

/** The plugins and the theme of each new WordPress site of a plan (docs/wordpress.md#defaults-of-a-plan). */
class WordPressPlanDefaultsTest extends TestCase
{
    /** @param array<string, mixed> $defaults */
    private function body(Plan $plan, array $defaults): array
    {
        return [...PlanController::present($plan->refresh()), 'wordpressDefaults' => $defaults];
    }

    public function test_an_administrator_sets_the_wordpress_defaults_of_a_plan(): void
    {
        $plan = $this->plan();
        $this->actingWith($this->user());

        $this->getJson('/api/v1/plans')->assertOk()->assertJsonPath('data.0.wordpressDefaults', ['plugins' => [], 'theme' => null]);
        $this->patchJson("/api/v1/plans/{$plan->id}", $this->body($plan, ['plugins' => ['wordfence', 'redis-cache'], 'theme' => 'astra']))->assertOk()
            ->assertJsonPath('wordpressDefaults', ['plugins' => ['wordfence', 'redis-cache'], 'theme' => 'astra']);

        // A request with no defaults keeps them.
        $body = PlanController::present($plan->refresh());
        unset($body['wordpressDefaults']);
        $this->patchJson("/api/v1/plans/{$plan->id}", $body)->assertOk()->assertJsonPath('wordpressDefaults.theme', 'astra');

        // Each plugin and the theme are slugs of WordPress.org. A plan has up to 10 plugins.
        foreach ([
            ['plugins' => ['--all']],
            ['plugins' => ['../x']],
            ['plugins' => ['wordfence', 'wordfence']],
            ['plugins' => array_map(fn (int $n) => "plugin-{$n}", range(1, 11))],
            ['plugins' => 'wordfence'],
            ['theme' => '--activate'],
            ['theme' => 'a/b'],
            ['plugins' => [], 'other' => true],
        ] as $defaults) {
            $this->patchJson("/api/v1/plans/{$plan->id}", $this->body($plan, $defaults))->assertUnprocessable();
        }
        $this->assertSame(['plugins' => ['wordfence', 'redis-cache'], 'theme' => 'astra'], $plan->refresh()->wordpress_defaults);

        // An empty object removes the defaults.
        $this->patchJson("/api/v1/plans/{$plan->id}", $this->body($plan, ['plugins' => [], 'theme' => null]))->assertOk()
            ->assertJsonPath('wordpressDefaults', ['plugins' => [], 'theme' => null]);
        $this->assertNull($plan->refresh()->wordpress_defaults);

        // An owner cannot change a plan.
        $this->actingWith($this->user(Role::Owner, $this->customer($plan)));
        $this->patchJson("/api/v1/plans/{$plan->id}", $this->body($plan, ['plugins' => ['wordfence']]))->assertForbidden();
    }

    public function test_a_new_wordpress_site_gets_the_plugins_and_the_theme_of_its_plan(): void
    {
        $plan = $this->plan(['wordpress_defaults' => ['plugins' => ['wordfence', 'redis-cache'], 'theme' => 'astra']]);
        $customer = $this->customer($plan);
        $website = $this->website($customer, $this->server(['agent_features' => [WordPress::FEATURE]]), $this->image());
        $this->actingWith($this->user(Role::Owner, $customer));

        // The install card shows the defaults of the plan of the website.
        $this->getJson("/api/v1/websites/{$website->id}/wordpress")->assertOk()
            ->assertJsonPath('planDefaults', ['plugins' => ['wordfence', 'redis-cache'], 'theme' => 'astra']);

        // The plugins of the plan come first. A plugin of the plan and of the request installs one time.
        $this->postJson("/api/v1/websites/{$website->id}/wordpress", ['title' => 'Acme', 'adminUser' => 'jane', 'adminEmail' => 'jane@acme.example', 'plugins' => ['woocommerce', 'wordfence']])
            ->assertAccepted();
        $install = AgentJob::where('action', AgentAction::InstallWordPress)->latest('id')->firstOrFail();
        $this->assertSame(['wordfence', 'redis-cache', 'woocommerce'], $install->payload['plugins']);
        $this->assertSame('astra', $install->payload['theme']);

        // WordPress works without the theme: the site is ready, and it tells the owner.
        app(JobOutcome::class)->started($install);
        app(JobOutcome::class)->finish($install, JobState::Succeeded, null, [
            'wordpress' => ['version' => '6.8.3', 'siteUrl' => 'https://acme.example', 'plugins' => [], 'themes' => [], 'checkedAt' => '2026-12-06T10:00:00Z'],
            'themeError' => 'astra: the agent activated twentytwentyfive again. WordPress does not load: PHP Fatal error: x',
        ]);
        $this->getJson("/api/v1/websites/{$website->id}/wordpress")->assertOk()
            ->assertJsonPath('wordpress.status', 'ready')
            ->assertJsonPath('wordpress.error', 'WordPress is installed, but the theme of the plan did not install or did not load. Activate a theme on the WordPress tab. astra: the agent activated twentytwentyfive again. WordPress does not load: PHP Fatal error: x.');
    }

    public function test_the_error_of_the_site_names_the_theme_and_each_plugin(): void
    {
        $plugins = array_map(fn (int $n) => "plugin-{$n}", range(1, 10));
        $plan = $this->plan(['wordpress_defaults' => ['plugins' => $plugins, 'theme' => 'astra']]);
        $customer = $this->customer($plan);
        $website = $this->website($customer, $this->server(['agent_features' => [WordPress::FEATURE]]), $this->image());
        $this->actingWith($this->user(Role::Owner, $customer));

        $requested = array_map(fn (int $n) => "request-{$n}", range(1, 10));
        $this->postJson("/api/v1/websites/{$website->id}/wordpress", ['title' => 'Acme', 'adminUser' => 'jane', 'adminEmail' => 'jane@acme.example', 'plugins' => $requested])->assertAccepted();
        $install = AgentJob::where('action', AgentAction::InstallWordPress)->latest('id')->firstOrFail();
        $this->assertCount(20, $install->payload['plugins']);

        // WordPress.org does not answer: all 20 plugins and the theme fail, each with a long error.
        $long = ': wp plugin install: '.str_repeat('An unexpected error occurred. ', 9);
        app(JobOutcome::class)->started($install);
        app(JobOutcome::class)->finish($install, JobState::Succeeded, null, [
            'wordpress' => ['version' => '6.8.3', 'siteUrl' => 'https://acme.example', 'plugins' => [], 'themes' => [], 'checkedAt' => '2026-12-06T10:00:00Z'],
            'pluginErrors' => array_map(fn (string $p) => $p.$long, [...$plugins, ...$requested]),
            'themeError' => 'astra: wp theme install: An unexpected error occurred.',
        ]);
        $error = $this->getJson("/api/v1/websites/{$website->id}/wordpress")->assertOk()->json('wordpress.error');
        $this->assertStringStartsWith('WordPress is installed, but the theme of the plan did not install or did not load. Activate a theme on the WordPress tab. astra: wp theme install: An unexpected error occurred. Some plugins did not install.', $error);
        foreach ([...$plugins, ...$requested] as $plugin) {
            $this->assertStringContainsString("{$plugin}: wp plugin install", $error);
        }
        $this->assertStringEndsWith('.', $error);
    }

    public function test_a_plan_with_no_defaults_sends_no_theme(): void
    {
        $customer = $this->customer();
        $website = $this->website($customer, $this->server(['agent_features' => [WordPress::FEATURE]]), $this->image());
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->postJson("/api/v1/websites/{$website->id}/wordpress", ['title' => 'Acme', 'adminUser' => 'jane', 'adminEmail' => 'jane@acme.example'])->assertAccepted();
        $install = AgentJob::where('action', AgentAction::InstallWordPress)->latest('id')->firstOrFail();
        $this->assertSame([], $install->payload['plugins']);
        $this->assertArrayNotHasKey('theme', $install->payload);
    }
}
