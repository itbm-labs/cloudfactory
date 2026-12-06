<?php

namespace Tests\Feature;

use App\Demo\Fixtures;
use App\Models\Project;
use App\Models\StackMember;
use App\Models\User;
use App\Models\Website;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The stack of the sample data (Database\Seeders\Demo\StackSeeder). */
class DemoStackTest extends TestCase
{
    public function test_a_preview_of_the_stored_file_changes_nothing_and_prune_keeps_the_hand_made_website(): void
    {
        config(['demo.enabled' => true, 'demo.step_ms' => 0]);
        Http::preventStrayRequests();
        $this->seed(DemoSeeder::class);
        $this->actingWith(User::where('email', Fixtures::USERS['owner'])->firstOrFail());
        $project = Project::where('name', 'Shop')->firstOrFail();
        $this->assertSame(6, StackMember::where('project_id', $project->id)->count());

        $file = $this->getJson("/api/v1/projects/{$project->id}/stack")->assertOk()->json('file');
        // The file has the names of the variables, with no values.
        $this->assertNotEmpty($file['websites']['orders']['environment']);
        $this->assertSame([], array_filter($file['websites']['orders']['environment'], fn ($value) => $value !== null));
        $answer = $this->postJson('/api/v1/stacks/preview', ['project' => 'Shop', 'stack' => $file, 'prune' => true])->assertOk()->json();
        $this->assertTrue($answer['valid'], json_encode($answer['errors']));
        $this->assertSame(['add' => 0, 'change' => 0, 'unchanged' => 6, 'retry' => 0, 'remove' => 0, 'keep' => 0], $answer['counts'], json_encode($answer['members']));

        // api.acme.example.com is in the same environment, but no stack made it.
        $api = Website::where('name', 'api.acme.example.com')->firstOrFail();
        $this->assertSame($project->environments()->where('name', 'production')->value('id'), $api->project_environment_id);
        $this->assertNotContains($api->id, array_column(array_column($answer['members'], 'resource'), 'id'));
    }
}
