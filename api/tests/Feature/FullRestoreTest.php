<?php

namespace Tests\Feature;

use App\Models\AgentJob;
use App\Models\Database;
use App\Models\Setting;
use App\Models\Snapshot;
use App\Models\Website;
use Tests\TestCase;

/** G18: a full restore of a website with its databases. */
class FullRestoreTest extends TestCase
{
    private Website $website;

    /** A website with a MariaDB database on its server, a database on a different server, and a snapshot. */
    private function snapshot(): Snapshot
    {
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => 's3:s3.example.com/bucket']);
        $this->website = $this->website($this->customer(), $this->server(), $this->image());
        $local = $this->databaseServerOf($this->website);
        $remote = $this->databaseServerOf($this->website, 'postgresql', ['server_id' => $this->server()->id]);
        $user = $this->website->unix_user;
        Database::create(['website_id' => $this->website->id, 'engine' => 'mariadb', 'name' => "{$user}_shop", 'database_server_id' => $local->id]);
        Database::create(['website_id' => $this->website->id, 'engine' => 'postgresql', 'name' => "{$user}_blog", 'database_server_id' => $remote->id]);
        Database::create(['website_id' => $this->website->id, 'engine' => 'mariadb', 'name' => "{$user}_nohash", 'database_server_id' => $local->id]);

        return Snapshot::create(['website_id' => $this->website->id, 'kind' => 'manual', 'restic_id' => 'abc12345', 'server_id' => $this->website->server_id, 'part' => Snapshot::WEBSITE,
            'databases' => ["mariadb:{$user}_shop", "postgresql:{$user}_blog", "mariadb:{$user}_old", "mariadb:{$user}_nohash"],
            'dump_hashes' => ["mariadb:{$user}_shop" => str_repeat('a', 64), "postgresql:{$user}_blog" => str_repeat('b', 64), "mariadb:{$user}_old" => str_repeat('c', 64)]]);
    }

    private function url(Snapshot $snapshot): string
    {
        return "/api/v1/websites/{$this->website->id}/snapshots/{$snapshot->id}/restore";
    }

    public function test_a_full_restore_restores_the_databases_on_the_server_of_the_website(): void
    {
        $snapshot = $this->snapshot();
        $this->actingWith($this->user());
        $user = $this->website->unix_user;

        $response = $this->postJson($this->url($snapshot), ['scope' => 'website'])->assertAccepted()
            ->assertJsonPath('databases', ["mariadb:{$user}_shop"])
            ->assertJsonPath('skippedDatabases.0.database', "postgresql:{$user}_blog")
            ->assertJsonPath('skippedDatabases.0.reason', 'The database is now in a database server on a different server. Restore it from a backup of that server.')
            ->assertJsonPath('skippedDatabases.1.database', "mariadb:{$user}_old")
            ->assertJsonPath('skippedDatabases.1.reason', 'The website does not have this database now. Make a database with this name, then restore the database from this backup.')
            ->assertJsonPath('skippedDatabases.2.database', "mariadb:{$user}_nohash")
            ->assertJsonPath('skippedDatabases.2.reason', 'The backup has no checked dump of this database.')
            ->assertJsonPath('job.title', 'Restore full website with 1 database');
        $job = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame($this->website->server_id, $job->server_id);
        $local = Database::where('name', "{$user}_shop")->sole();
        $this->assertSame([['engine' => 'mariadb', 'name' => "{$user}_shop", 'dumpSha256' => str_repeat('a', 64), 'databaseServer' => $local->database_server_id]], $job->payload['databases']);
        $this->assertSame($this->website->customer_id, $job->payload['customer']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Restored from backup', 'target' => "acme.example full website with the databases {$user}_shop"]);
    }

    public function test_a_full_restore_can_keep_the_databases(): void
    {
        $snapshot = $this->snapshot();
        // A token that can change only the websites can restore the files only.
        $this->actingWith($this->user(), ['backups:write', 'websites:write']);
        $this->postJson($this->url($snapshot), ['scope' => 'website'])->assertForbidden()->assertJsonPath('message', 'This restore needs a token with the scope databases:write.');

        $response = $this->postJson($this->url($snapshot), ['scope' => 'website', 'includeDatabases' => false])->assertAccepted()
            ->assertJsonPath('databases', [])->assertJsonPath('skippedDatabases', [])
            ->assertJsonPath('job.title', 'Restore full website');
        $this->assertArrayNotHasKey('databases', AgentJob::findOrFail($response->json('job.id'))->payload);
        $this->postJson($this->url($snapshot), ['scope' => 'file', 'item' => '/public/index.php', 'includeDatabases' => true])->assertJsonValidationErrors('includeDatabases');
    }
}
