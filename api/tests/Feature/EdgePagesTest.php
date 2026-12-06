<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Website;
use App\Services\EdgePages;
use Tests\TestCase;

/**
 * The texts of the pages that the visitors of a website see in place of the website
 * (App\Services\EdgePages). The administrator changes the pages of the default brand, and a
 * reseller changes the pages of its own brand.
 */
class EdgePagesTest extends TestCase
{
    /** A website in maintenance mode, of a customer of the default brand or of a reseller. */
    private function inMaintenance(Customer $customer, string $name): Website
    {
        return $this->website($customer, $this->server(), $this->image(), $name, ['edge' => ['maintenance' => ['enabled' => true, 'allow' => [], 'message' => null]]]);
    }

    /** @return array{Customer, Customer} */
    private function reseller(): array
    {
        $reseller = $this->customer(attributes: ['role' => 'reseller', 'name' => 'Agency Ltd', 'email' => 'ops@agency.example', 'branding' => ['name' => 'Agency Hosting', 'colour' => '#7c2d12', 'supportEmail' => 'help@agency.example']]);
        $owner = $this->customer(attributes: ['reseller_id' => $reseller->id, 'name' => 'Client Ltd', 'email' => 'it@client.example']);

        return [$reseller, $owner];
    }

    public function test_the_administrator_changes_the_texts_of_the_default_brand(): void
    {
        $website = $this->inMaintenance($this->customer(), 'acme.example');
        $this->website($website->customer, $website->server, $website->image, 'running.acme.example');
        $this->actingWith($this->user());

        $this->getJson('/api/v1/edge-pages')->assertOk()
            ->assertJsonPath('pages.maintenance', ['title' => null, 'message' => null])
            ->assertJsonPath('defaults.maintenance.title', 'This website is in maintenance');

        // The website in maintenance mode gets the new page at once. The other website gets
        // it with its next job.
        $this->putJson('/api/v1/edge-pages', ['pages' => ['maintenance' => ['title' => ' Back soon ', 'message' => '<script>alert(1)</script>']]])->assertOk()
            ->assertJsonPath('pages.maintenance', ['title' => 'Back soon', 'message' => '<script>alert(1)</script>'])
            ->assertJsonPath('pages.stopped', ['title' => null, 'message' => null])
            ->assertJsonPath('jobs', 1);
        $job = AgentJob::sole();
        $this->assertSame(AgentAction::SetWebsiteEdge, $job->action);
        $this->assertSame($website->id, $job->website_id);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed the website pages', 'target' => 'Default brand: maintenance']);

        // A text is plain text. The page has no script.
        $page = EdgePages::maintenancePage($website->fresh());
        $this->assertStringContainsString('<h1>Back soon</h1><p>&lt;script&gt;alert(1)&lt;/script&gt;</p>', $page);
        $this->assertStringNotContainsString('<script', $page);

        // The same texts make no job. A null text goes back to the built-in text.
        $this->putJson('/api/v1/edge-pages', ['pages' => ['maintenance' => ['title' => 'Back soon']]])->assertOk()->assertJsonPath('jobs', 0);
        $this->putJson('/api/v1/edge-pages', ['pages' => ['maintenance' => ['title' => null, 'message' => '']]])->assertOk()
            ->assertJsonPath('pages.maintenance', ['title' => null, 'message' => null])->assertJsonPath('jobs', 1);
        $this->assertSame([], EdgePages::saved(null));
    }

    public function test_the_preview_shows_texts_that_are_not_saved(): void
    {
        $this->actingWith($this->user());
        $this->putJson('/api/v1/edge-pages', ['pages' => ['stopped' => ['title' => 'Closed']]])->assertOk();

        $html = $this->postJson('/api/v1/edge-pages/preview', ['page' => 'stopped', 'message' => "Line one\nLine two"])->assertOk()->json('html');
        $this->assertStringContainsString('<h1>Closed</h1><p>Line one<br>Line two</p>', $html);
        $this->assertStringContainsString('Sign in to Cloudfactory', $html);
        $html = $this->postJson('/api/v1/edge-pages/preview', ['page' => 'newWebsite', 'title' => 'Hello'])->assertOk()->json('html');
        $this->assertStringContainsString('<h1>Hello</h1><p>Upload your files with SFTP', $html);
        $this->assertSame([], EdgePages::saved(null)['newWebsite'] ?? []);
    }

    public function test_a_reseller_has_its_own_texts_and_never_gets_the_texts_of_the_administrator(): void
    {
        [$reseller, $owner] = $this->reseller();
        $theirs = $this->inMaintenance($owner, 'client.example');
        $ours = $this->inMaintenance($this->customer(), 'acme.example');
        $this->actingWith($this->user());
        $this->putJson('/api/v1/edge-pages', ['pages' => ['maintenance' => ['title' => 'Hostco maintenance']]])->assertOk()->assertJsonPath('jobs', 1);
        $this->assertSame($ours->id, AgentJob::sole()->website_id);

        // The customer of the reseller sees the brand of the reseller and the built-in text.
        $page = EdgePages::maintenancePage($theirs->fresh());
        $this->assertStringContainsString('<header>Agency Hosting</header>', $page);
        $this->assertStringContainsString('--brand:#7c2d12', $page);
        $this->assertStringContainsString('<h1>This website is in maintenance</h1>', $page);
        $this->assertStringNotContainsString('Hostco', $page);
        $this->assertStringNotContainsString('Cloudfactory', $page);

        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(Role::Reseller, $reseller));
        $this->getJson('/api/v1/edge-pages')->assertOk()->assertJsonPath('pages.maintenance.title', null);
        $this->putJson('/api/v1/edge-pages', ['pages' => ['maintenance' => ['title' => 'Agency maintenance']]])->assertOk()->assertJsonPath('jobs', 1);
        $this->assertSame(2, AgentJob::where('website_id', $theirs->id)->count() + AgentJob::where('website_id', $ours->id)->count());
        $this->assertDatabaseHas('audit_entries', ['action' => 'Changed the website pages', 'target' => 'Agency Ltd: maintenance']);
        $this->assertStringContainsString('<h1>Agency maintenance</h1>', EdgePages::maintenancePage($theirs->fresh()));
        $this->assertStringContainsString('<h1>Hostco maintenance</h1>', EdgePages::maintenancePage($ours->fresh()));
        // The suspended page of the reseller has the support email of the reseller.
        $this->assertStringContainsString('<a href="mailto:help@agency.example">help@agency.example</a>', EdgePages::render('suspended', $owner));
    }

    public function test_a_change_of_the_brand_sends_the_new_pages(): void
    {
        [$reseller, $owner] = $this->reseller();
        $this->inMaintenance($owner, 'client.example');
        $this->actingWith($this->user(Role::Reseller, $reseller));

        // The name of the brand is on the page. The logo is not.
        $this->patchJson("/api/v1/customers/{$reseller->id}", ['branding' => ['name' => 'Agency Cloud']])->assertOk();
        $this->assertSame(1, AgentJob::where('action', AgentAction::SetWebsiteEdge)->count());
        $this->patchJson("/api/v1/customers/{$reseller->id}", ['branding' => ['name' => 'Agency Cloud']])->assertOk();
        $this->assertSame(1, AgentJob::where('action', AgentAction::SetWebsiteEdge)->count());
    }

    public function test_only_an_administrator_or_a_reseller_changes_the_pages(): void
    {
        $customer = $this->customer();
        $this->actingWith($this->user(Role::Owner, $customer));
        $this->getJson('/api/v1/edge-pages')->assertForbidden();
        $this->putJson('/api/v1/edge-pages', ['pages' => ['maintenance' => ['title' => 'Mine']]])->assertForbidden();
        $this->postJson('/api/v1/edge-pages/preview', ['page' => 'maintenance'])->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingWith($this->user(), ['customers:read']);
        $this->getJson('/api/v1/edge-pages')->assertOk();
        $this->putJson('/api/v1/edge-pages', ['pages' => ['maintenance' => ['title' => 'Mine']]])->assertForbidden();
        $this->assertSame([], EdgePages::saved(null));
    }

    public function test_the_api_refuses_texts_that_are_not_plain_text(): void
    {
        $this->actingWith($this->user());
        $bad = [
            'pages' => ['pages' => ['other' => ['title' => 'x']]],
            'pages.maintenance' => ['pages' => ['maintenance' => ['colour' => 'red']]],
            'pages.maintenance.title' => ['pages' => ['maintenance' => ['title' => "Two\nlines"]]],
            'pages.stopped.message' => ['pages' => ['stopped' => ['message' => "Bell\x07"]]],
        ];
        foreach ($bad as $field => $body) {
            $this->putJson('/api/v1/edge-pages', $body)->assertJsonValidationErrors($field);
        }
        $this->putJson('/api/v1/edge-pages', ['pages' => ['suspended' => ['title' => str_repeat('a', 121)]]])->assertJsonValidationErrors('pages.suspended.title');
        $this->postJson('/api/v1/edge-pages/preview', ['page' => 'home'])->assertJsonValidationErrors('page');
        $this->assertSame([], EdgePages::saved(null));
    }
}
