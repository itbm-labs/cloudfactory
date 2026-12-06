<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\TeamRole;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DatabaseDump;
use App\Models\DatabaseServer;
use App\Models\Pack;
use App\Models\Server;
use App\Models\Website;
use App\Services\DatabaseDumps;
use App\Services\Exports\AccountExports;
use App\Services\JobOutcome;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The dumps of a database (docs/databases.md): a user exports a database and downloads the
 * dump, or sends a dump in parts and imports it.
 */
class DatabaseDumpTest extends TestCase
{
    private string $dir;

    private Customer $customer;

    private Server $web;

    private Website $website;

    private Database $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/cf-dumps-'.bin2hex(random_bytes(4));
        config(['cloudfactory.exports.path' => $this->dir, 'cloudfactory.exports.reserve_bytes' => 0]);
        $this->customer = $this->customer();
        $this->web = $this->server(['name' => 'web-1', 'local' => true, 'certificate_fingerprint' => self::LOCAL_FINGERPRINT, 'agent_token_hash' => hash('sha256', 'cfa_web')]);
        $this->website = $this->website($this->customer, $this->web, $this->image());
        $mariadb = $this->databaseServerOf($this->website);
        $this->shop = Database::create(['website_id' => $this->website->id, 'engine' => 'mariadb', 'name' => $this->website->unix_user.'_shop', 'database_server_id' => $mariadb->id, 'size_bytes' => 300 * 1024 ** 2]);
        $this->actingWith($this->user(Role::Owner, $this->customer));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            exec('rm -rf '.escapeshellarg($this->dir));
        }
        parent::tearDown();
    }

    private function url(Database $database, string $rest = ''): string
    {
        return "/api/v1/websites/{$database->website_id}/databases/{$database->id}{$rest}";
    }

    private function finish(string $jobId, JobState $state = JobState::Succeeded, array $result = [], ?string $error = null): void
    {
        $error ??= $state === JobState::Failed ? 'mariadb: ERROR 1050 (42S01) at line 3: Table \'orders\' already exists' : null;
        app(JobOutcome::class)->finish(AgentJob::findOrFail($jobId), $state, $error, $result);
    }

    /** A piece of an export from the agent of a server. */
    private function piece(string $dumpId, int $offset, string $bytes, string $token = 'cfa_web'): TestResponse
    {
        return $this->call('PUT', "/api/agent/v1/database-dumps/{$dumpId}/file?offset={$offset}", [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => "Bearer {$token}",
            'X-Cloudfactory-Direct-Cert-Sha256' => self::LOCAL_FINGERPRINT,
            'Accept' => 'application/json',
            'Content-Type' => 'application/octet-stream',
        ]), $bytes);
    }

    /** A part of an import from the user. */
    private function part(Database $database, string $dumpId, int $offset, string $bytes): TestResponse
    {
        return $this->call('PUT', $this->url($database, "/imports/{$dumpId}/parts?offset={$offset}"), server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/octet-stream'], content: $bytes);
    }

    /** An uploaded import of the content. */
    private function uploaded(Database $database, string $content): string
    {
        $id = $this->postJson($this->url($database, '/imports'), ['fileName' => 'shop.sql.gz', 'sizeBytes' => strlen($content), 'replace' => true])->assertCreated()->json('dump.id');
        $this->part($database, $id, 0, $content)->assertOk()->assertJsonPath('status', DatabaseDump::UPLOADED);

        return $id;
    }

    public function test_an_export_goes_to_the_panel_and_the_user_downloads_it(): void
    {
        $response = $this->postJson($this->url($this->shop, '/dumps'))->assertAccepted()
            ->assertJsonPath('dump.direction', DatabaseDump::EXPORT)->assertJsonPath('dump.status', DatabaseDump::RUNNING)->assertJsonPath('dump.sizeBytes', null)->assertJsonPath('dump.receivedBytes', 0);
        $id = $response->json('dump.id');
        $job = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame(AgentAction::ExportDatabase, $job->action);
        $this->assertSame(['Send the dump'], $job->steps);
        $this->assertSame($this->web->id, $job->server_id);
        $this->assertEquals([
            'dumpId' => $id, 'websiteId' => $this->website->id, 'unixUser' => $this->website->unix_user, 'engine' => 'mariadb', 'name' => $this->shop->name,
            'databaseServer' => $this->shop->database_server_id, 'customer' => $this->customer->id,
        ], $job->payload);
        $this->assertMatchesRegularExpression('/^'.$this->shop->name.'-\d{8}-\d{4}\.sql\.gz$/', $response->json('dump.fileName'));

        // One export of a database at a time.
        $this->postJson($this->url($this->shop, '/dumps'))->assertUnprocessable()->assertJsonValidationErrors('database');
        // The file is not ready.
        $this->getJson($this->url($this->shop, "/dumps/{$id}/download-link"))->assertConflict();

        // The agent sends the dump in pieces. A piece that does not start at the end gets 409
        // with the size that the panel has. Offset 0 starts the file again.
        $this->piece($id, 0, 'gzip-')->assertOk()->assertJson(['sizeBytes' => 5]);
        $this->piece($id, 9, 'x')->assertConflict()->assertJson(['sizeBytes' => 5]);
        $this->piece($id, 5, 'bytes')->assertOk()->assertJson(['sizeBytes' => 10]);
        // A different agent does not find the dump.
        $other = $this->server(['name' => 'web-2', 'local' => true, 'certificate_fingerprint' => self::LOCAL_FINGERPRINT, 'agent_token_hash' => hash('sha256', 'cfa_other')]);
        $this->assertNotSame($other->id, $job->server_id);
        $this->piece($id, 10, 'x', 'cfa_other')->assertNotFound();

        // The result of the job gives the size and the hash of the file.
        $this->finish($job->id, JobState::Succeeded, ['sizeBytes' => 10, 'sha256' => hash('sha256', 'gzip-bytes')]);
        $dump = DatabaseDump::findOrFail($id);
        $this->assertSame([DatabaseDump::READY, 10, hash('sha256', 'gzip-bytes')], [$dump->status, $dump->size_bytes, $dump->sha256]);
        $this->assertEqualsWithDelta(now()->addDays(7)->getTimestamp(), $dump->expires_at->getTimestamp(), 5);
        // A piece after the end of the job is refused.
        $this->piece($id, 10, 'x')->assertStatus(410);

        $this->getJson($this->url($this->shop, '/dumps'))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', DatabaseDump::READY)->assertJsonPath('data.0.sizeBytes', 10)->assertJsonPath('data.0.expiresAt', $dump->expires_at->toIso8601String());
        $link = $this->getJson($this->url($this->shop, "/dumps/{$id}/download-link"))->assertOk()
            ->assertJsonPath('fileName', $dump->file_name)->assertJsonPath('sizeBytes', 10)->assertJsonPath('sha256', $dump->sha256)->json('url');
        $this->assertStringStartsWith("/api/v1/database-dump-downloads/{$id}?expires=", $link);

        // The link needs no token. A range continues a download.
        $this->app['auth']->forgetGuards();
        $download = $this->get($link)->assertOk();
        $this->assertSame('gzip-bytes', $download->streamedContent());
        $this->assertStringContainsString($dump->file_name, (string) $download->headers->get('Content-Disposition'));
        $this->assertSame('-bytes', $this->get($link, ['Range' => 'bytes=4-'])->assertStatus(206)->streamedContent());
        // A link with a different signature is refused.
        $this->get(str_replace('signature=', 'signature=0', $link))->assertForbidden();
    }

    public function test_a_failed_or_incomplete_export_has_no_file(): void
    {
        $response = $this->postJson($this->url($this->shop, '/dumps'))->assertAccepted();
        $id = $response->json('dump.id');
        $this->piece($id, 0, 'part')->assertOk();
        $this->assertFileExists(DatabaseDumps::file(DatabaseDump::findOrFail($id)));
        $this->finish($response->json('job.id'), JobState::Failed);
        $dump = DatabaseDump::findOrFail($id);
        $this->assertSame(DatabaseDump::FAILED, $dump->status);
        $this->assertNull($dump->path);
        $this->assertFileDoesNotExist($this->dir."/database-dumps/{$id}/dump");

        // The result gives a size that the panel does not have.
        $response = $this->postJson($this->url($this->shop, '/dumps'))->assertAccepted();
        $id = $response->json('dump.id');
        $this->piece($id, 0, 'part')->assertOk();
        $this->finish($response->json('job.id'), JobState::Succeeded, ['sizeBytes' => 9, 'sha256' => hash('sha256', 'part')]);
        $this->assertSame([DatabaseDump::FAILED, 'The panel did not get all of the dump from the server.'], [DatabaseDump::findOrFail($id)->status, DatabaseDump::findOrFail($id)->error]);
    }

    public function test_an_import_comes_in_parts_and_loads_as_a_user_of_the_database(): void
    {
        $this->shop->update(['extensions' => []]);
        $id = $this->postJson($this->url($this->shop, '/imports'), ['fileName' => 'shop.sql.gz', 'sizeBytes' => 10, 'replace' => true])->assertCreated()
            ->assertJsonPath('dump.status', DatabaseDump::UPLOADING)->assertJsonPath('dump.direction', DatabaseDump::IMPORT)->assertJsonPath('dump.sizeBytes', 10)->assertJsonPath('dump.receivedBytes', 0)->json('dump.id');
        // The import does not start before the panel has all of the file.
        $this->postJson($this->url($this->shop, "/imports/{$id}/start"), ['replace' => true])->assertConflict();

        $this->part($this->shop, $id, 0, 'abcdef')->assertOk()->assertJsonPath('receivedBytes', 6)->assertJsonPath('status', DatabaseDump::UPLOADING);
        // A part that the client sends again after a connection error.
        $this->part($this->shop, $id, 0, 'abcdef')->assertConflict()->assertJsonPath('receivedBytes', 6);
        // A part larger than the rest of the file.
        $this->part($this->shop, $id, 6, 'ghijklmn')->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->part($this->shop, $id, 6, 'ghij')->assertOk()->assertJsonPath('receivedBytes', 10)->assertJsonPath('status', DatabaseDump::UPLOADED);
        $this->part($this->shop, $id, 10, 'x')->assertConflict();
        $this->assertSame('abcdefghij', file_get_contents(DatabaseDumps::file(DatabaseDump::findOrFail($id))));

        // "Replace" or "Add" is necessary.
        $this->postJson($this->url($this->shop, "/imports/{$id}/start"), [])->assertUnprocessable()->assertJsonValidationErrors('replace');
        $response = $this->postJson($this->url($this->shop, "/imports/{$id}/start"), ['replace' => true])->assertAccepted()
            ->assertJsonPath('dump.status', DatabaseDump::RUNNING)->assertJsonPath('dump.replace', true);
        $job = AgentJob::findOrFail($response->json('job.id'));
        $this->assertSame([AgentAction::ImportDatabase, ['Get the dump', 'Load dump'], $this->web->id], [$job->action, $job->steps, $job->server_id]);
        $this->assertEquals([
            'dumpId' => $id, 'sizeBytes' => 10, 'websiteId' => $this->website->id, 'unixUser' => $this->website->unix_user, 'engine' => 'mariadb',
            'name' => $this->shop->name, 'add' => false, 'extensions' => [], 'databaseServer' => $this->shop->database_server_id, 'customer' => $this->customer->id,
        ], $job->payload);
        $this->assertNull($job->import_id);
        // One start only.
        $this->postJson($this->url($this->shop, "/imports/{$id}/start"), ['replace' => true])->assertConflict();
        $this->deleteJson($this->url($this->shop, "/dumps/{$id}"))->assertConflict();

        // The agent of the job downloads the file. No other agent can.
        $this->server(['name' => 'web-2', 'local' => true, 'certificate_fingerprint' => self::LOCAL_FINGERPRINT, 'agent_token_hash' => hash('sha256', 'cfa_other')]);
        $this->asLocalAgent('cfa_other')->get("/api/agent/v1/database-dumps/{$id}/file")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $file = $this->asLocalAgent('cfa_web')->get("/api/agent/v1/database-dumps/{$id}/file")->assertOk();
        $this->assertSame('abcdefghij', $file->streamedContent());

        // The panel removes the file when the job ends.
        $this->finish($job->id);
        $dump = DatabaseDump::findOrFail($id);
        $this->assertSame([DatabaseDump::IMPORTED, null], [$dump->status, $dump->path]);
        $this->assertFileDoesNotExist($this->dir."/database-dumps/{$id}/dump");
        $this->app['auth']->forgetGuards();
        $this->asLocalAgent('cfa_web')->get("/api/agent/v1/database-dumps/{$id}/file")->assertNotFound();
    }

    public function test_a_failed_import_with_add_keeps_the_error(): void
    {
        $postgres = $this->website->databases()->create(['engine' => 'postgresql', 'name' => $this->website->unix_user.'_app', 'database_server_id' => $this->databaseServerOf($this->website, 'postgresql')->id, 'extensions' => ['postgis', 'vector']]);
        $id = $this->uploaded($postgres, 'PGDMP');
        $jobId = $this->postJson($this->url($postgres, "/imports/{$id}/start"), ['replace' => false])->assertAccepted()->assertJsonPath('dump.replace', false)->json('job.id');
        $job = AgentJob::findOrFail($jobId);
        $this->assertSame([true, ['postgis', 'vector'], 'postgresql'], [$job->payload['add'], $job->payload['extensions'], $job->payload['engine']]);
        $this->assertSame("Import into database {$postgres->name}", $job->title);

        $this->finish($jobId, JobState::Failed);
        $this->getJson($this->url($postgres, '/dumps'))->assertOk()->assertJsonPath('data.0.status', DatabaseDump::FAILED)
            ->assertJsonPath('data.0.error', "mariadb: ERROR 1050 (42S01) at line 3: Table 'orders' already exists");
        $this->assertNull(DatabaseDump::findOrFail($id)->path);
    }

    /** Audit finding S9: a customer does not see the internal details of the server in an error. */
    public function test_a_customer_does_not_see_the_internal_error_of_the_server(): void
    {
        $postgres = $this->website->databases()->create(['engine' => 'postgresql', 'name' => $this->website->unix_user.'_app', 'database_server_id' => $this->databaseServerOf($this->website, 'postgresql')->id]);
        $id = $this->uploaded($postgres, 'SELECT 1;');
        $jobId = $this->postJson($this->url($postgres, "/imports/{$id}/start"), ['replace' => true])->assertAccepted()->json('job.id');
        $job = AgentJob::findOrFail($jobId);
        app(JobOutcome::class)->progress($job, 1);
        $internal = 'runuser -u '.$this->website->unix_user.' -- env XDG_RUNTIME_DIR=/run/user/1001 podman exec -i --env-file /run/cloudfactory/secrets/abc cf-postgresql-x psql --host=127.0.0.1 --username=cfrestore_0a1b: exit status 3: ERROR: syntax error';
        $this->finish($jobId, JobState::Failed, error: $internal);

        $public = 'The step "Load dump" failed on the server. Your provider can see the details.';
        $this->assertSame($public, DatabaseDump::findOrFail($id)->error);
        $this->getJson($this->url($postgres, '/dumps'))->assertOk()->assertJsonPath('data.0.status', DatabaseDump::FAILED)->assertJsonPath('data.0.error', $public);
        // An administrator sees the full error of the job.
        $this->actingWith($this->user(Role::Administrator));
        $this->getJson($this->url($postgres, '/dumps'))->assertOk()->assertJsonPath('data.0.error', $internal);
        // The job is gone: the record keeps the error for all users.
        AgentJob::whereKey($jobId)->delete();
        $this->getJson($this->url($postgres, '/dumps'))->assertOk()->assertJsonPath('data.0.error', $public);
    }

    public function test_valkey_and_pack_engines(): void
    {
        $valkey = $this->website->databases()->create(['engine' => 'valkey', 'name' => 'cache', 'number' => 0, 'database_server_id' => $this->databaseServerOf($this->website, 'valkey')->id]);
        $this->postJson($this->url($valkey, '/dumps'))->assertUnprocessable()->assertJsonValidationErrors('database');
        $this->postJson($this->url($valkey, '/imports'), ['fileName' => 'cache.rdb', 'sizeBytes' => 10, 'replace' => true])->assertUnprocessable()->assertJsonValidationErrors('database');

        // A pack has the operation "dump": an export works. Its restore replaces the data as the
        // administrator of the engine, so the panel does not import a dump into it.
        Pack::forceCreate(['slug' => 'mysql', 'name' => 'MySQL', 'version' => '8.4.13', 'publisher' => 'Example', 'kind' => 'database', 'database_port' => 20000,
            'manifest' => (string) file_get_contents(base_path('../plugins/packs/mysql/pack.json'))]);
        $server = DatabaseServer::create(['customer_id' => $this->customer->id, 'server_id' => $this->web->id, 'plan_id' => $this->website->plan_id, 'engine' => 'mysql',
            'name' => 'mysql-1', 'port' => 20000, 'status' => DatabaseServer::RUNNING, 'limits' => ['vcpus' => 1, 'memoryBytes' => 1024 ** 3, 'diskBytes' => 5 * 1024 ** 3]]);
        $mysql = $this->website->databases()->create(['engine' => 'mysql', 'name' => $this->website->unix_user.'_crm', 'database_server_id' => $server->id]);
        $response = $this->postJson($this->url($mysql, '/dumps'))->assertAccepted();
        $this->assertSame('mysql', AgentJob::findOrFail($response->json('job.id'))->payload['engine']);
        $this->assertStringEndsWith('.dump.gz', $response->json('dump.fileName'));
        $this->postJson($this->url($mysql, '/imports'), ['fileName' => 'crm.sql', 'sizeBytes' => 10, 'replace' => true])->assertUnprocessable()
            ->assertJsonPath('errors.database.0', 'The panel cannot import a dump into a MySQL database. Only MariaDB and PostgreSQL databases have imports. Load the dump with the tools of MySQL.');
    }

    public function test_a_dump_larger_than_the_free_disk_space_of_the_database_server_is_refused(): void
    {
        // The database server has 5 GiB, with 4.5 GiB used. The database has 300 MiB.
        $this->shop->databaseServer->update(['usage' => ['memoryBytes' => 0, 'diskBytes' => (int) (4.5 * 1024 ** 3), 'diskSizeBytes' => 0]]);
        $this->postJson($this->url($this->shop, '/imports'), ['fileName' => 'big.sql', 'sizeBytes' => 900 * 1024 ** 2, 'replace' => true])->assertUnprocessable()
            ->assertJsonPath('errors.sizeBytes.0', 'The dump has 900 MiB. The database server mariadb-1 has 812 MiB of free disk space when the data of the database goes. Make the dump smaller, or give the database server a plan with more disk space.');
        // 700 MiB fits with "Replace" only. The panel refuses "Add" before the upload.
        $this->postJson($this->url($this->shop, '/imports'), ['fileName' => 'big.sql', 'sizeBytes' => 700 * 1024 ** 2])->assertUnprocessable()
            ->assertJsonPath('errors.replace.0', 'Select "Replace" or "Add".');
        $this->postJson($this->url($this->shop, '/imports'), ['fileName' => 'big.sql', 'sizeBytes' => 700 * 1024 ** 2, 'replace' => false])->assertUnprocessable()
            ->assertJsonPath('errors.sizeBytes.0', 'The dump has 700 MiB. The database server mariadb-1 has 512 MiB of free disk space. Select "Replace" to remove the data of the database first, make the dump smaller, or give the database server a plan with more disk space.');
        $this->assertSame(0, DatabaseDump::count());
        // The start checks again, with the choice of the start.
        $id = $this->uploadedSize($this->shop, 700 * 1024 ** 2);
        $this->postJson($this->url($this->shop, "/imports/{$id}/start"), ['replace' => false])->assertUnprocessable()->assertJsonValidationErrors('replace');
        $this->postJson($this->url($this->shop, "/imports/{$id}/start"), ['replace' => true])->assertAccepted();
        // The size limit of an upload.
        config(['cloudfactory.imports.max_bytes' => 1024]);
        $this->postJson($this->url($this->shop, '/imports'), ['fileName' => 'big.sql', 'sizeBytes' => 2048, 'replace' => true])->assertUnprocessable()->assertJsonValidationErrors('sizeBytes');
    }

    /** An import that the panel has all of, with no file: the test changes the record. */
    private function uploadedSize(Database $database, int $size): string
    {
        $id = $this->postJson($this->url($database, '/imports'), ['fileName' => 'shop.sql', 'sizeBytes' => $size, 'replace' => true])->assertCreated()->json('dump.id');
        DatabaseDump::whereKey($id)->update(['received_bytes' => $size, 'status' => DatabaseDump::UPLOADED]);

        return $id;
    }

    public function test_scopes_team_roles_and_suspension(): void
    {
        $id = $this->uploaded($this->shop, 'x');
        $ready = DatabaseDump::create(['database_id' => $this->shop->id, 'direction' => DatabaseDump::EXPORT, 'status' => DatabaseDump::READY, 'file_name' => 'shop.sql.gz', 'size_bytes' => 1]);

        // A token with databases:read lists the dumps, and cannot download or change one.
        $this->actingWith($this->user(Role::Owner, $this->customer), ['databases:read']);
        $this->getJson($this->url($this->shop, '/dumps'))->assertOk()->assertJsonCount(2, 'data');
        $this->getJson($this->url($this->shop, "/dumps/{$ready->id}/download-link"))->assertForbidden();
        $this->postJson($this->url($this->shop, '/dumps'))->assertForbidden();
        $this->postJson($this->url($this->shop, "/imports/{$id}/start"), ['replace' => true])->assertForbidden();

        // A team member with a list of websites sees only those websites.
        $other = $this->website($this->customer, $this->web, $this->image(), 'other.example');
        $member = $this->user(Role::Owner, $this->customer);
        $member->forceFill(['team_role' => TeamRole::Collaborator, 'limited_websites' => true])->save();
        $member->websites()->sync([$other->id]);
        $this->actingWith($member);
        $this->getJson($this->url($this->shop, '/dumps'))->assertNotFound();

        // A suspended customer imports nothing. The users of the customer cannot sign in, so an
        // administrator tries.
        $this->actingWith($this->user(Role::Administrator));
        $this->customer->update(['suspended' => true]);
        $this->postJson($this->url($this->shop, '/imports'), ['fileName' => 'shop.sql', 'sizeBytes' => 1, 'replace' => true])->assertConflict();
        $this->postJson($this->url($this->shop, "/imports/{$id}/start"), ['replace' => true])->assertConflict();
    }

    public function test_the_panel_removes_the_files_that_expired_and_keeps_three_dumps(): void
    {
        // An uploaded import, which is in progress, and four exports: the newest three exports stay.
        $upload = $this->uploaded($this->shop, 'abc');
        $ids = [];
        foreach (range(1, 4) as $i) {
            $this->travel(1)->minutes();
            $response = $this->postJson($this->url($this->shop, '/dumps'))->assertAccepted();
            $this->piece($response->json('dump.id'), 0, "dump{$i}")->assertOk();
            $this->finish($response->json('job.id'), JobState::Succeeded, ['sizeBytes' => 5, 'sha256' => hash('sha256', "dump{$i}")]);
            $ids[] = $response->json('dump.id');
        }
        $this->assertFalse(DatabaseDump::whereKey($ids[0])->exists());
        $this->assertFileDoesNotExist($this->dir."/database-dumps/{$ids[0]}/dump");
        $this->assertSame(3, DatabaseDump::where(['database_id' => $this->shop->id, 'direction' => DatabaseDump::EXPORT])->count());
        $this->assertTrue(DatabaseDump::whereKey($upload)->exists());

        // A file of a dump that does not exist.
        mkdir($this->dir.'/database-dumps/01jgone0000000000000000000', 0700, true);
        file_put_contents($this->dir.'/database-dumps/01jgone0000000000000000000/dump', 'old');
        // An export with no job after a day fails.
        $stuck = DatabaseDump::create(['database_id' => $this->shop->id, 'direction' => DatabaseDump::EXPORT, 'status' => DatabaseDump::RUNNING, 'file_name' => 'x.sql.gz']);

        $this->travel(8)->days();
        $this->artisan('cloudfactory:expire-database-dumps')->assertSuccessful();
        foreach ([$ids[1], $ids[2], $ids[3], $upload] as $id) {
            $dump = DatabaseDump::findOrFail($id);
            $this->assertSame([DatabaseDump::EXPIRED, null], [$dump->status, $dump->path], $id);
            $this->assertFileDoesNotExist($this->dir."/database-dumps/{$id}/dump");
        }
        $this->assertDirectoryDoesNotExist($this->dir.'/database-dumps/01jgone0000000000000000000');
        $this->assertSame(DatabaseDump::FAILED, $stuck->fresh()->status);
        // An expired dump has no download.
        $this->getJson($this->url($this->shop, "/dumps/{$ids[3]}/download-link"))->assertConflict();
    }

    /** Uploads that do not end cannot fill the disk of the panel. */
    public function test_a_database_has_one_open_import_for_one_day(): void
    {
        // A new import removes the import of the database that did not start, and its file.
        $first = $this->postJson($this->url($this->shop, '/imports'), ['fileName' => 'one.sql', 'sizeBytes' => 10, 'replace' => true])->assertCreated()->json('dump.id');
        $this->part($this->shop, $first, 0, 'abc')->assertOk();
        $uploaded = $this->uploaded($this->shop, 'xyz');
        $this->assertFalse(DatabaseDump::whereKey($first)->exists());
        $this->assertDirectoryDoesNotExist($this->dir."/database-dumps/{$first}");
        $this->part($this->shop, $first, 3, 'def')->assertNotFound();
        $second = $this->postJson($this->url($this->shop, '/imports'), ['fileName' => 'two.sql', 'sizeBytes' => 10, 'replace' => true])->assertCreated()->json('dump.id');
        $this->assertFalse(DatabaseDump::whereKey($uploaded)->exists());
        $this->assertSame([$second], DatabaseDump::where('database_id', $this->shop->id)->pluck('id')->all());
        // An import that runs stays.
        $running = $this->uploaded($this->shop, 'abc');
        $this->postJson($this->url($this->shop, "/imports/{$running}/start"), ['replace' => true])->assertAccepted();
        $this->postJson($this->url($this->shop, '/imports'), ['fileName' => 'three.sql', 'sizeBytes' => 10, 'replace' => true])->assertCreated();
        $this->assertSame(DatabaseDump::RUNNING, DatabaseDump::findOrFail($running)->status);

        // The panel waits for the parts of the open imports of all databases: a new import of
        // a different database that does not fit with them is refused.
        $open = DatabaseDump::where(['database_id' => $this->shop->id, 'status' => DatabaseDump::UPLOADING])->sole();
        $open->update(['size_bytes' => AccountExports::freeBytes()]);
        $blog = Database::create(['website_id' => $this->website->id, 'engine' => 'mariadb', 'name' => $this->website->unix_user.'_blog', 'database_server_id' => $this->shop->database_server_id]);
        $this->postJson($this->url($blog, '/imports'), ['fileName' => 'blog.sql', 'sizeBytes' => 1, 'replace' => true])->assertUnprocessable()
            ->assertJsonPath('errors.sizeBytes.0', 'The panel does not have enough free disk space for the dump now. Speak to your provider.');
        $this->postJson($this->url($blog, '/dumps'))->assertUnprocessable()->assertJsonValidationErrors('database');
        // The new import of the same database removes the open import.
        $this->postJson($this->url($this->shop, '/imports'), ['fileName' => 'four.sql', 'sizeBytes' => 1, 'replace' => true])->assertCreated();
        $this->postJson($this->url($blog, '/imports'), ['fileName' => 'blog.sql', 'sizeBytes' => 1, 'replace' => true])->assertCreated();

        // An import that does not start in one day after its last part expires.
        $late = $this->uploaded($blog, 'abc');
        $this->assertEqualsWithDelta(now()->addDay()->getTimestamp(), DatabaseDump::findOrFail($late)->expires_at->getTimestamp(), 5);
        $this->travel(25)->hours();
        $this->artisan('cloudfactory:expire-database-dumps')->assertSuccessful();
        $this->assertSame([DatabaseDump::EXPIRED, null], [DatabaseDump::findOrFail($late)->status, DatabaseDump::findOrFail($late)->path]);
        $this->postJson($this->url($blog, "/imports/{$late}/start"), ['replace' => true])->assertConflict()
            ->assertJsonPath('message', 'The import got no part and did not start for one day, so the panel removed the file. Send the file again.');
    }

    /** A slow upload of a large file can take more than one day. */
    public function test_each_part_keeps_an_open_import_for_one_more_day(): void
    {
        $id = $this->postJson($this->url($this->shop, '/imports'), ['fileName' => 'big.sql', 'sizeBytes' => 9, 'replace' => true])->assertCreated()->json('dump.id');
        $this->part($this->shop, $id, 0, 'abc')->assertOk();
        $this->travel(12)->hours();
        $this->part($this->shop, $id, 3, 'def')->assertOk();
        $this->assertEqualsWithDelta(now()->addDay()->getTimestamp(), DatabaseDump::findOrFail($id)->expires_at->getTimestamp(), 5);

        // 25 hours after the start, and 13 hours after the last part.
        $this->travel(13)->hours();
        $this->artisan('cloudfactory:expire-database-dumps')->assertSuccessful();
        $this->assertSame(DatabaseDump::UPLOADING, DatabaseDump::findOrFail($id)->status);
        $this->part($this->shop, $id, 6, 'ghi')->assertOk()->assertJsonPath('status', DatabaseDump::UPLOADED);
        $this->getJson($this->url($this->shop, '/dumps'))->assertOk()
            ->assertJsonPath('data.0.expiresAt', DatabaseDump::findOrFail($id)->expires_at->toIso8601String());

        // A part with a wrong offset does not keep the import.
        $blog = Database::create(['website_id' => $this->website->id, 'engine' => 'mariadb', 'name' => $this->website->unix_user.'_blog', 'database_server_id' => $this->shop->database_server_id]);
        $other = $this->postJson($this->url($blog, '/imports'), ['fileName' => 'blog.sql', 'sizeBytes' => 9, 'replace' => true])->assertCreated()->json('dump.id');
        $this->part($blog, $other, 0, 'abc')->assertOk();
        $this->travel(23)->hours();
        $this->part($blog, $other, 0, 'abc')->assertConflict();
        $this->travel(2)->hours();
        $this->artisan('cloudfactory:expire-database-dumps')->assertSuccessful();
        $this->assertSame(DatabaseDump::EXPIRED, DatabaseDump::findOrFail($other)->status);
        $this->assertSame(DatabaseDump::EXPIRED, DatabaseDump::findOrFail($id)->status);
        $this->assertFileDoesNotExist($this->dir."/database-dumps/{$id}/dump");
    }

    /** The user starts an import at the time that it expires. */
    public function test_the_expiry_checks_each_dump_again_with_a_lock(): void
    {
        $id = $this->uploaded($this->shop, 'abc');
        $this->travel(25)->hours();
        $started = false;
        DB::listen(function (QueryExecuted $q) use ($id, &$started) {
            // The import starts after the panel selected the dumps that expired.
            if (! $started && preg_match('/^select .* from [`"]database_dumps[`"] where [`"]status[`"] in/', $q->sql)) {
                $started = true;
                app(DatabaseDumps::class)->startImport($this->shop, DatabaseDump::findOrFail($id), true);
            }
        });
        $this->artisan('cloudfactory:expire-database-dumps')->assertSuccessful();
        $this->assertTrue($started);
        $this->assertSame(DatabaseDump::RUNNING, DatabaseDump::findOrFail($id)->status);
        $this->assertFileExists($this->dir."/database-dumps/{$id}/dump");
    }

    public function test_a_user_removes_a_dump(): void
    {
        $id = $this->uploaded($this->shop, 'abc');
        $this->deleteJson($this->url($this->shop, "/dumps/{$id}"))->assertNoContent();
        $this->assertFalse(DatabaseDump::whereKey($id)->exists());
        $this->assertDirectoryDoesNotExist($this->dir."/database-dumps/{$id}");
        // A dump of a different database is not found.
        $other = Database::create(['website_id' => $this->website->id, 'engine' => 'mariadb', 'name' => $this->website->unix_user.'_blog', 'database_server_id' => $this->shop->database_server_id]);
        $id = $this->uploaded($this->shop, 'abc');
        $this->deleteJson($this->url($other, "/dumps/{$id}"))->assertNotFound();
        $this->part($other, $id, 0, 'x')->assertNotFound();
    }
}
