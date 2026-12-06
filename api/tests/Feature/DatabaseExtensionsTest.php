<?php

namespace Tests\Feature;

use App\Demo\RunDemoJob;
use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DatabaseServer;
use App\Models\Setting;
use App\Models\Snapshot;
use App\Models\Website;
use App\Services\DatabaseExtensions;
use App\Services\JobDispatcher;
use App\Services\JobOutcome;
use App\Validation\InputRules;
use Tests\TestCase;

/**
 * The PostgreSQL extensions of a database (docs/databases.md): a user turns them on when it
 * makes a database, and changes them later. The agent makes them as the superuser.
 */
class DatabaseExtensionsTest extends TestCase
{
    private Customer $customer;

    private Website $website;

    private DatabaseServer $postgres;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = $this->customer();
        $server = $this->server(['database_engines' => ['mariadb', 'postgresql', 'valkey']]);
        $this->website = $this->website($this->customer, $server, $this->image());
        $this->postgres = $this->databaseServerOf($this->website, 'postgresql');
        $this->actingWith($this->user(Role::Owner, $this->customer));
    }

    private function finish(string $jobId, JobState $state = JobState::Succeeded, array $result = []): AgentJob
    {
        $job = AgentJob::findOrFail($jobId);
        app(JobOutcome::class)->finish($job, $state, $state === JobState::Failed ? 'Objects of the database use the extension vector' : null, $result);

        return $job->fresh();
    }

    private function database(string $engine = 'postgresql', array $extensions = []): Database
    {
        $server = $engine === 'postgresql' ? $this->postgres : $this->databaseServerOf($this->website, $engine);

        return $this->website->databases()->create(['engine' => $engine, 'name' => $this->website->unix_user.'_'.$engine, 'database_server_id' => $server->id, 'extensions' => $extensions]);
    }

    private function databasesUrl(): string
    {
        return "/api/v1/websites/{$this->website->id}/databases";
    }

    public function test_a_new_postgresql_database_gets_its_extensions(): void
    {
        $response = $this->postJson($this->databasesUrl(), ['engine' => 'postgresql', 'name' => 'app', 'extensions' => ['vector', 'pg_trgm']])->assertAccepted();

        // The list is in alphabetical order. The agent makes the extensions in the job that
        // makes the database.
        $job = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame(AgentAction::CreateDatabase, $job->action);
        $this->assertSame(['pg_trgm', 'vector'], $job->payload['extensions']);
        $this->assertSame(['pg_trgm', 'vector'], Database::findOrFail($response->json('id'))->extensions);
        $this->finish($job->id);
        $this->getJson($this->databasesUrl())->assertOk()->assertJsonPath('databases.0.extensions', ['pg_trgm', 'vector']);

        // A database with no extensions has an empty list. The job has no list.
        $id = $this->postJson($this->databasesUrl(), ['engine' => 'postgresql', 'name' => 'plain'])->assertAccepted()->json('job.id');
        $this->assertArrayNotHasKey('extensions', AgentJob::findOrFail($id)->payload);
        $this->assertSame([], Database::where('name', $this->website->unix_user.'_plain')->sole()->extensions);
    }

    public function test_a_new_database_refuses_bad_extensions(): void
    {
        foreach ([
            'a different engine' => ['engine' => 'mariadb', 'extensions' => ['vector']],
            'Valkey' => ['engine' => 'valkey', 'extensions' => ['vector']],
            'an extension that is not in the list' => ['engine' => 'postgresql', 'extensions' => ['dblink']],
            'an extension two times' => ['engine' => 'postgresql', 'extensions' => ['vector', 'vector']],
            'a name with a quote' => ['engine' => 'postgresql', 'extensions' => ['vector"; DROP DATABASE postgres; --']],
            'not a list' => ['engine' => 'postgresql', 'extensions' => 'vector'],
        ] as $case => $request) {
            $errors = array_keys($this->postJson($this->databasesUrl(), $request + ['name' => 'app'])->assertUnprocessable()->json('errors'));
            $this->assertSame(['extensions'], array_unique(array_map(fn (string $key) => explode('.', $key)[0], $errors)), $case);
            $this->assertSame(0, Database::count(), $case);
        }
        // A different engine with an empty list is correct.
        $this->postJson($this->databasesUrl(), ['engine' => 'mariadb', 'name' => 'shop', 'extensions' => []])->assertAccepted();
    }

    public function test_a_change_starts_a_job_and_the_list_changes_when_the_job_succeeds(): void
    {
        $database = $this->database(extensions: ['pg_trgm', 'vector']);
        $url = "{$this->databasesUrl()}/{$database->id}";

        $response = $this->patchJson($url, ['extensions' => ['vector', 'postgis']])->assertAccepted()
            // The answer has the extensions that the database has now.
            ->assertJsonPath('database.extensions', ['pg_trgm', 'vector']);
        $job = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame(AgentAction::SetDatabaseExtensions, $job->action);
        $this->assertSame(['Set extensions'], $job->steps);
        $this->assertSame($this->postgres->server_id, $job->server_id);
        $this->assertSame($this->postgres->id, $job->database_server_id);
        // The agent removes only the extensions that the user turned off.
        $this->assertSame(['postgis', 'vector'], $job->payload['extensions']);
        $this->assertSame(['pg_trgm'], $job->payload['remove']);
        $this->assertSame(['postgresql', $database->name, $this->postgres->id, $this->customer->id], [$job->payload['engine'], $job->payload['name'], $job->payload['databaseServer'], $job->payload['customer']]);
        $this->assertSame(['pg_trgm', 'vector'], $database->fresh()->extensions);

        // Each job has the full list, so a second change waits for the first one.
        $this->patchJson($url, ['extensions' => []])->assertConflict();
        $this->finish($job->id);
        $this->assertSame(['postgis', 'vector'], $database->fresh()->extensions);
        $this->getJson($this->databasesUrl())->assertJsonPath('databases.0.extensions', ['postgis', 'vector']);

        // The job fails when objects use an extension. The database keeps its extensions, and
        // the panel keeps its list.
        $id = $this->patchJson($url, ['extensions' => []])->assertAccepted()->json('job.id');
        $this->assertSame(['postgis', 'vector'], AgentJob::findOrFail($id)->payload['remove']);
        $this->finish($id, JobState::Failed);
        $this->assertSame(['postgis', 'vector'], $database->fresh()->extensions);
        $this->getJson("/api/v1/jobs/{$id}")->assertJsonPath('data.error', 'Objects of the database use the extension vector');
    }

    public function test_only_a_postgresql_database_has_extensions(): void
    {
        foreach (['mariadb', 'valkey'] as $engine) {
            $database = $this->database($engine);
            // Also an empty list: the agent refuses each change of a different engine.
            foreach ([['vector'], []] as $extensions) {
                $this->patchJson("{$this->databasesUrl()}/{$database->id}", ['extensions' => $extensions])->assertUnprocessable()->assertJsonValidationErrors('extensions');
            }
        }
        $database = $this->database();
        $url = "{$this->databasesUrl()}/{$database->id}";
        $this->patchJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('extensions');
        $this->patchJson($url, ['extensions' => ['plpgsql']])->assertUnprocessable()->assertJsonValidationErrors('extensions.0');
        // A database server that moves to a different server cannot change now.
        $this->postgres->update(['status' => DatabaseServer::MOVING]);
        $this->patchJson($url, ['extensions' => ['vector']])->assertUnprocessable()->assertJsonValidationErrors('database');
        // The database server of a suspended customer does not change.
        $this->postgres->update(['status' => DatabaseServer::RUNNING]);
        $this->customer->update(['suspended' => true]);
        $this->patchJson($url, ['extensions' => ['vector']])->assertConflict();
        $this->assertSame(0, AgentJob::count());
    }

    /** The job has the list of the row in the database, not the list of an old copy of it. */
    public function test_a_change_reads_the_list_again_under_a_lock(): void
    {
        $database = $this->database(extensions: ['vector']);
        $old = Database::findOrFail($database->id);
        $database->update(['extensions' => ['pg_trgm', 'vector']]);

        $job = DatabaseExtensions::change(app(JobDispatcher::class), $this->website, $old, ['vector']);

        $this->assertSame(['pg_trgm'], $job->payload['remove']);
    }

    public function test_a_change_needs_the_scope_and_the_website(): void
    {
        $database = $this->database();
        $url = "{$this->databasesUrl()}/{$database->id}";
        $this->actingWith($this->user(Role::Owner, $this->customer), ['databases:read']);
        $this->patchJson($url, ['extensions' => ['vector']])->assertForbidden();

        // A different customer cannot see the website.
        $this->actingWith($this->user(Role::Owner, $this->customer(null, ['email' => 'it@other.example'])));
        $this->patchJson($url, ['extensions' => ['vector']])->assertNotFound();
        $this->assertSame(0, AgentJob::count());
    }

    public function test_a_staging_copy_has_the_extensions_of_its_source(): void
    {
        $this->database(extensions: ['postgis', 'vector']);
        $this->actingWith($this->user());

        $copy = $this->postJson("/api/v1/websites/{$this->website->id}/staging")->assertAccepted()->json('website.id');

        $this->assertSame(['postgis', 'vector'], Database::where('website_id', $copy)->sole()->extensions);
    }

    /**
     * A backup records the extensions that each dump does not have. A restore makes them, also
     * in a database that the user made again with no extensions.
     */
    public function test_a_restore_makes_the_extensions_of_the_backup(): void
    {
        $database = $this->database(extensions: ['pg_trgm', 'postgis', 'vector']);
        $item = "postgresql:{$database->name}";
        $this->actingWith($this->user());
        $this->putJson('/api/v1/backup-policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => 's3:s3.amazonaws.com/backups'])->assertOk();
        $jobId = $this->postJson("/api/v1/websites/{$this->website->id}/snapshots")->assertAccepted()->json('job.id');
        // The panel keeps only the names of the set, for a PostgreSQL database.
        $this->finish($jobId, result: ['snapshotId' => 'abc123', 'sizeBytes' => 1024, 'dumps' => [$item => str_repeat('a', 64)], 'extensions' => [
            $item => ['postgis', 'vector', 'dblink', ['plpgsql']],
            'mariadb:'.$this->website->unix_user.'_shop' => ['vector'],
            'postgresql:'.$this->website->unix_user.'_other' => 'vector',
        ]]);
        $snapshot = $this->website->snapshots()->sole();
        $this->assertSame([$item => ['postgis', 'vector']], $snapshot->dump_extensions);

        $database->delete();
        $again = $this->database();
        $restore = "/api/v1/websites/{$this->website->id}/snapshots/{$snapshot->id}/restore";
        $jobId = $this->postJson($restore, ['scope' => 'database', 'item' => $item])->assertAccepted()->json('job.id');
        $this->assertSame(['postgis', 'vector'], AgentJob::findOrFail($jobId)->payload['extensions']);
        // A failed restore does not change the list.
        $this->finish($jobId, JobState::Failed);
        $this->assertSame([], $again->fresh()->extensions);

        // The database has the extensions of the backup and its own extensions.
        $again->update(['extensions' => ['hstore']]);
        $jobId = $this->postJson($restore, ['scope' => 'database', 'item' => $item])->assertAccepted()->json('job.id');
        $this->finish($jobId);
        $this->assertSame(['hstore', 'postgis', 'vector'], $again->fresh()->extensions);

        // A full restore and a dump with no extensions do not change the list.
        $this->assertArrayNotHasKey('extensions', AgentJob::findOrFail($this->postJson($restore, ['scope' => 'website'])->assertAccepted()->json('job.id'))->payload);
        AgentJob::whereIn('state', ['queued', 'running'])->update(['state' => 'succeeded']);
        $snapshot->update(['dump_extensions' => null]);
        $jobId = $this->postJson($restore, ['scope' => 'database', 'item' => $item])->assertAccepted()->json('job.id');
        $this->assertSame([], AgentJob::findOrFail($jobId)->payload['extensions']);
        $again->update(['extensions' => []]);
        $this->finish($jobId);
        $this->assertSame([], $again->fresh()->extensions);
    }

    /** A full restore gives the extensions of each PostgreSQL dump, and its success adds them to the list. */
    public function test_a_full_restore_makes_the_extensions_of_each_database(): void
    {
        $database = $this->database(extensions: ['hstore']);
        $item = "postgresql:{$database->name}";
        $snapshot = Snapshot::create(['website_id' => $this->website->id, 'kind' => 'manual', 'restic_id' => 'abc12345', 'server_id' => $this->website->server_id, 'part' => Snapshot::WEBSITE,
            'databases' => [$item], 'dump_hashes' => [$item => str_repeat('a', 64)], 'dump_extensions' => [$item => ['postgis', 'vector']]]);
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => 's3:s3.example.com/bucket']);
        $this->actingWith($this->user());
        $jobId = $this->postJson("/api/v1/websites/{$this->website->id}/snapshots/{$snapshot->id}/restore", ['scope' => 'website'])->assertAccepted()
            ->assertJsonPath('databases', [$item])->json('job.id');
        $payload = AgentJob::findOrFail($jobId)->payload;
        $this->assertSame(['postgis', 'vector'], $payload['databases'][0]['extensions']);
        $this->assertArrayNotHasKey('extensions', $payload);
        $this->finish($jobId);
        $this->assertSame(['hstore', 'postgis', 'vector'], $database->fresh()->extensions);
    }

    public function test_the_demo_agent_keeps_pgvector_that_a_table_uses(): void
    {
        $database = $this->database(extensions: ['pg_trgm', 'vector']);
        $url = "{$this->databasesUrl()}/{$database->id}";
        $job = AgentJob::findOrFail($this->patchJson($url, ['extensions' => ['pg_trgm']])->json('job.id'));
        $this->assertSame(0, RunDemoJob::failure($job)['step']);
        $this->assertStringContainsString('Objects of the database use the extension vector', RunDemoJob::failure($job)['error']);
        $this->finish($job->id, JobState::Failed);

        $job = AgentJob::findOrFail($this->patchJson($url, ['extensions' => ['vector']])->json('job.id'));
        $this->assertNull(RunDemoJob::failure($job));
    }

    /** The API document has the set of the input rules. */
    public function test_the_api_document_has_each_extension(): void
    {
        $this->assertSame(1, preg_match('/^    PostgresExtension:\n      type: string\n      enum: \[([^\]]*)\]$/m', (string) file_get_contents(base_path('../openapi/openapi.yaml')), $m));

        $this->assertSame(InputRules::POSTGRES_EXTENSIONS, explode(', ', $m[1]));
    }
}
