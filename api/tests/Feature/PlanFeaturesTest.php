<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Controllers\Api\PlanController;
use App\Models\Plan;
use App\Plans\PlanFeatures;
use App\Plans\PlanLimit;
use App\Plans\PlanSwitch;
use Tests\TestCase;

/** The switches and the limits of a plan (app/Plans, docs/development.md#plan-features). */
class PlanFeaturesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        PlanFeatures::use([
            new class extends PlanSwitch
            {
                public function key(): string
                {
                    return 'example_switch';
                }

                public function label(): string
                {
                    return 'Example switch';
                }

                public function description(): string
                {
                    return 'A switch for the test.';
                }

                public function default(): bool
                {
                    return false;
                }
            },
            new class extends PlanLimit
            {
                public function key(): string
                {
                    return 'example_limit';
                }

                public function label(): string
                {
                    return 'Example limit';
                }

                public function description(): string
                {
                    return 'A limit for the test.';
                }

                public function default(): int
                {
                    return 2;
                }

                public function max(): int
                {
                    return 10;
                }
            },
        ]);
    }

    protected function tearDown(): void
    {
        PlanFeatures::use(null);
        parent::tearDown();
    }

    public function test_the_api_lists_the_features_in_the_order_of_their_keys(): void
    {
        $this->actingWith($this->user());

        $this->getJson('/api/v1/plan-features')->assertOk()->assertExactJson(['data' => [
            ['key' => 'example_limit', 'kind' => 'limit', 'label' => 'Example limit', 'description' => 'A limit for the test.', 'default' => 2, 'unit' => 'count', 'max' => 10],
            ['key' => 'example_switch', 'kind' => 'switch', 'label' => 'Example switch', 'description' => 'A switch for the test.', 'default' => false],
        ]]);
    }

    public function test_a_plan_gives_the_default_of_each_feature_that_it_does_not_set(): void
    {
        $plan = $this->plan();
        $this->actingWith($this->user());

        $this->getJson('/api/v1/plans')->assertOk()->assertJsonPath('data.0.features', ['example_limit' => 2, 'example_switch' => false]);
        $this->assertFalse($plan->allows('example_switch'));
        $this->assertSame(2, $plan->limit('example_limit'));
    }

    public function test_an_administrator_sets_the_features_and_keeps_the_values_that_the_request_does_not_give(): void
    {
        $plan = $this->plan();
        $this->actingWith($this->user());

        $this->patchJson("/api/v1/plans/{$plan->id}", $this->body($plan, ['example_switch' => true]))->assertOk();
        $this->patchJson("/api/v1/plans/{$plan->id}", $this->body($plan, ['example_limit' => 7]))->assertOk();

        $plan->refresh();
        $this->assertSame(['example_limit' => 7, 'example_switch' => true], $plan->features);
        $this->assertTrue($plan->allows('example_switch'));
        $this->assertSame(7, $plan->limit('example_limit'));
    }

    public function test_the_api_refuses_an_unknown_feature_and_a_value_out_of_range(): void
    {
        $plan = $this->plan();
        $this->actingWith($this->user());

        $this->patchJson("/api/v1/plans/{$plan->id}", $this->body($plan, ['unknown' => true]))->assertJsonValidationErrors('features');
        $this->patchJson("/api/v1/plans/{$plan->id}", $this->body($plan, ['example_limit' => 11]))->assertJsonValidationErrors('features.example_limit');
        $this->patchJson("/api/v1/plans/{$plan->id}", $this->body($plan, ['example_switch' => 'yes']))->assertJsonValidationErrors('features.example_switch');
        $this->assertNull($plan->refresh()->features);
    }

    public function test_a_reseller_cannot_change_the_features(): void
    {
        $plan = $this->plan();
        $this->actingWith($this->user(Role::Reseller, $this->customer($plan, ['role' => 'reseller'])));

        $this->patchJson("/api/v1/plans/{$plan->id}", $this->body($plan, ['example_switch' => true]))->assertForbidden();
    }

    /**
     * A request that changes a plan: the plan as the API gives it, with these features.
     *
     * @param  array<string, mixed>  $features
     * @return array<string, mixed>
     */
    private function body(Plan $plan, array $features): array
    {
        return [...PlanController::present($plan->refresh()), 'features' => $features];
    }
}
