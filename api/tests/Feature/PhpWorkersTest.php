<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\Image;
use App\Models\Website;
use Tests\TestCase;

/** The PHP worker limit of a website: the plan limit php_workers, and a smaller number of the website. */
class PhpWorkersTest extends TestCase
{
    private function job(Website $website): ?AgentJob
    {
        return AgentJob::where('website_id', $website->id)->where('action', AgentAction::SetRuntime->value)->orderByDesc('id')->first();
    }

    public function test_an_owner_sets_a_smaller_number_of_workers(): void
    {
        $customer = $this->customer($this->plan(['features' => ['php_workers' => 8]]));
        $website = $this->website($customer, $this->server(), $this->image());
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['phpWorkers' => 9])
            ->assertJsonValidationErrors(['phpWorkers' => 'The Business plan permits at most 8 PHP workers.']);
        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['phpWorkers' => 0])->assertJsonValidationErrors('phpWorkers');

        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['phpWorkers' => 3])->assertAccepted()
            ->assertJsonPath('website.runtime.phpWorkers', 3)->assertJsonPath('job.action', 'SetRuntime');
        $this->assertSame(3, $this->job($website)->payload['website']['phpWorkers']);

        // Null gives the website the limit of the plan again.
        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['phpWorkers' => null])->assertAccepted()
            ->assertJsonPath('website.runtime.phpWorkers', null);
        $this->assertSame(8, $this->job($website)->payload['website']['phpWorkers']);
    }

    public function test_a_website_with_no_php_has_no_workers(): void
    {
        $customer = $this->customer();
        $node = Image::create(['name' => 'Node.js 24', 'family' => 'node', 'runtime_version' => '24', 'reference' => 'ghcr.io/cloudfactory/node24', 'tag' => '0.2.0', 'signature_verified' => true]);
        $website = $this->website($customer, $this->server(), $node, attributes: ['command' => 'npm start', 'extensions' => []]);
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['phpWorkers' => 2])
            ->assertJsonValidationErrors(['phpWorkers' => 'Only a PHP website has PHP workers.']);
        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['command' => 'node server.js'])->assertAccepted();
        $this->assertSame(0, $this->job($website)->payload['website']['phpWorkers']);
    }

    public function test_a_smaller_limit_of_the_plan_reaches_the_websites(): void
    {
        $plan = $this->plan();
        $website = $this->website($this->customer($plan), $this->server(), $this->image());
        $few = $this->website($this->customer($plan), $this->server(), $this->image(), 'few.example', ['php_workers' => 2]);
        $this->actingWith($this->user());

        $this->patchJson("/api/v1/plans/{$plan->id}", [
            'name' => 'Business', 'websites' => 10, 'mailboxes' => 10, 'databases' => 10, 'phpExtensions' => $plan->php_extensions,
            'limits' => $plan->limits, 'features' => ['php_workers' => 4],
        ])->assertOk()->assertJsonPath('features.php_workers', 4);

        $this->assertSame('Apply PHP workers of the plan', $this->job($website)->title);
        $this->assertSame(4, $this->job($website)->payload['website']['phpWorkers']);
        $this->assertNull($this->job($few), 'A website with 2 workers keeps 2.');
        $this->assertSame(2, $few->fresh()->php_workers);
    }

    public function test_a_change_of_the_plan_of_a_website_applies_the_limit(): void
    {
        $customer = $this->customer();
        $website = $this->website($customer, $this->server(), $this->image(), attributes: ['php_workers' => 6]);
        $small = $this->plan(['name' => 'Small', 'features' => ['php_workers' => 2]]);
        $this->actingWith($this->user());

        $this->patchJson("/api/v1/websites/{$website->id}", ['planId' => $small->id])->assertOk();
        $this->assertSame(2, $this->job($website)->payload['website']['phpWorkers']);
        // The website keeps its number for a larger plan.
        $this->assertSame(6, $website->fresh()->php_workers);
    }

    public function test_a_background_worker_has_no_php_workers(): void
    {
        $customer = $this->customer();
        $website = $this->website($customer, $this->server(), $this->image(), attributes: ['kind' => Website::WORKER, 'command' => 'php artisan queue:work']);
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->putJson("/api/v1/websites/{$website->id}/runtime", ['phpWorkers' => 2])
            ->assertJsonValidationErrors(['phpWorkers' => 'A background worker answers no requests, so it has no PHP workers.']);
    }

    public function test_the_owner_sees_the_limit_of_the_plan_of_the_website(): void
    {
        // A website can have a plan that is not the plan of the customer. The owner cannot read
        // that plan, so the website gives its limit.
        $customer = $this->customer($this->plan(['features' => ['php_workers' => 10]]));
        $small = $this->plan(['name' => 'Small', 'features' => ['php_workers' => 4]]);
        $website = $this->website($customer, $this->server(), $this->image(), attributes: ['plan_id' => $small->id]);
        $this->actingWith($this->user(Role::Owner, $customer));

        $this->getJson("/api/v1/websites/{$website->id}")->assertOk()
            ->assertJsonPath('data.runtime.phpWorkers', null)->assertJsonPath('data.runtime.phpWorkersLimit', 4);
        $this->getJson('/api/v1/websites')->assertOk()->assertJsonPath('data.0.runtime.phpWorkersLimit', 4);
    }
}
