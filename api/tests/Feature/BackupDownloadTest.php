<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\Role;
use App\Enums\TeamRole;
use App\Jobs\BuildAccountExport;
use App\Models\AccountExport;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\Database;
use App\Models\DnsZone;
use App\Models\Server;
use App\Models\Setting;
use App\Models\Snapshot;
use App\Models\Website;
use App\Services\AgentClient;
use App\Services\Exports\AccountExports;
use App\Services\JobOutcome;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** G18: the download of a backup, as an account export of one snapshot of a website. */
class BackupDownloadTest extends TestCase
{
    private string $dir;

    private Customer $customer;

    private Server $web;

    private Website $website;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->dir = sys_get_temp_dir().'/cf-exports-'.bin2hex(random_bytes(4));
        config(['cloudfactory.exports.path' => $this->dir, 'cloudfactory.exports.reserve_bytes' => 0]);
        Setting::put('backup_policy', ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => 's3:s3.example.com/bucket']);
        $this->customer = $this->customer();
        $this->web = $this->server(['name' => 'web-1', 'local' => true, 'certificate_pem' => 'x', 'certificate_fingerprint' => self::LOCAL_FINGERPRINT, 'agent_token_hash' => hash('sha256', 'cfa_web')]);
        $this->website = $this->website($this->customer, $this->web, $this->image(), 'acme.example', ['environment' => ['APP_KEY' => 'base64:secret']]);
        $mariadb = $this->databaseServerOf($this->website);
        Database::create(['website_id' => $this->website->id, 'engine' => 'mariadb', 'name' => 'acme_shop', 'database_server_id' => $mariadb->id]);
        Database::create(['website_id' => $this->website->id, 'engine' => 'mariadb', 'name' => 'acme_new', 'database_server_id' => $mariadb->id]);
        // The account has more than the website: the download has only the website.
        DnsZone::create(['customer_id' => $this->customer->id, 'name' => 'acme.example', 'serial' => 2026112901, 'status' => DnsZone::ACTIVE]);
        $this->website($this->customer, $this->web, $this->image(['name' => 'Other']), 'blog.example');
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            exec('rm -rf '.escapeshellarg($this->dir));
        }
        parent::tearDown();
    }

    private function snapshot(array $attributes = []): Snapshot
    {
        $snapshot = Snapshot::create($attributes + ['website_id' => $this->website->id, 'kind' => 'scheduled', 'restic_id' => 'abc12345', 'server_id' => $this->web->id, 'part' => Snapshot::WEBSITE,
            'databases' => ['mariadb:acme_shop', 'mariadb:acme_old', 'valkey:0'], 'dump_hashes' => []]);
        $snapshot->forceFill(['created_at' => Carbon::parse('2026-11-29 03:00:12')])->save();

        return $snapshot;
    }

    private function url(Snapshot $snapshot): string
    {
        return "/api/v1/websites/{$this->website->id}/snapshots/{$snapshot->id}/download";
    }

    private function owner(array $scopes = ['*']): void
    {
        $this->actingWith($this->user(Role::Owner, $this->customer), $scopes);
    }

    /** The agent sends each part with this content, and the job succeeds. */
    private function send(AgentJob $job, array $content): void
    {
        $parts = [];
        foreach (AccountExport::whereHas('parts', fn ($q) => $q->where('agent_job_id', $job->id))->sole()->parts as $part) {
            $bytes = $content[$part->path];
            $this->call('PUT', "/api/agent/v1/export-parts/{$part->id}?offset=0", [], [], [], $this->transformHeadersToServerVars([
                'Authorization' => 'Bearer cfa_web', 'X-Cloudfactory-Direct-Cert-Sha256' => self::LOCAL_FINGERPRINT,
                'Accept' => 'application/json', 'Content-Type' => 'application/octet-stream',
            ]), $bytes)->assertOk();
            $parts[$part->id] = ['sizeBytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        }
        app(JobOutcome::class)->finish($job, JobState::Succeeded, null, ['parts' => $parts]);
    }

    /**
     * The members of a tar archive with short names: path => content.
     *
     * @return array<string, string>
     */
    private static function untar(string $tar): array
    {
        $files = [];
        for ($offset = 0; $offset + 512 <= strlen($tar) && substr($tar, $offset, 512) !== str_repeat("\0", 512);) {
            $size = octdec(trim(substr($tar, $offset + 124, 12), "\0 "));
            $files[rtrim(substr($tar, $offset, 100), "\0")] = substr($tar, $offset + 512, $size);
            $offset += 512 + (int) (ceil($size / 512) * 512);
        }

        return $files;
    }

    public function test_an_owner_downloads_a_backup_of_a_website(): void
    {
        $snapshot = $this->snapshot();
        $this->owner();

        $made = $this->postJson($this->url($snapshot))->assertStatus(202)
            ->assertJsonPath('state', 'running')->assertJsonPath('parts.total', 3)
            ->assertJsonPath('backup', ['websiteId' => $this->website->id, 'websiteName' => 'acme.example', 'snapshotId' => $snapshot->id, 'createdAt' => '2026-11-29T03:00:12+00:00']);
        $export = AccountExport::findOrFail($made->json('id'));
        $this->assertSame([$this->website->id, $snapshot->id], [$export->website_id, $export->snapshot_id]);

        // One job on the server of the snapshot, from the snapshot in the repository of that
        // server. No Valkey data.
        $job = AgentJob::where('action', AgentAction::ExportWebsite->value)->sole();
        $this->assertSame([$this->web->id, $this->website->id], [$job->server_id, $job->website_id]);
        $this->assertSame('Prepare the download of the backup of acme.example from 2026-11-29 03:00 UTC', $job->title);
        $this->assertSame('abc12345', $job->payload['snapshotId']);
        $this->assertSame('s3:s3.example.com/bucket/servers/'.$this->web->id, $job->payload['target']);
        $files = $export->parts->firstWhere('path', 'websites/acme.example/files.tar.gz');
        $this->assertSame($files->id, $job->payload['filesPart']);
        $this->assertSame(['mariadb:acme_old', 'mariadb:acme_shop'], array_map(fn ($d) => "{$d['engine']}:{$d['name']}", collect($job->payload['databases'])->sortBy('name')->values()->all()));
        // The agent gets the credentials of the repository with the job. The job does not keep them.
        $sent = null;
        Http::fake(function ($request) use (&$sent) {
            $sent = (array) $request->data()['credentials'];

            return Http::response(['jobId' => 'x']);
        });
        app(AgentClient::class)->send(AgentJob::with('server')->findOrFail($job->id));
        $this->assertSame($this->web->backupPassword(), $sent['RESTIC_PASSWORD']);
        $this->assertArrayNotHasKey('credentials', $job->payload);
        $this->assertDatabaseHas('audit_entries', ['action' => 'Started backup download', 'target' => 'acme.example 2026-11-29 03:00 UTC']);

        // A second request gets the same download.
        $this->postJson($this->url($snapshot))->assertStatus(202)->assertJsonPath('id', $export->id);
        $this->assertSame(1, AgentJob::where('action', AgentAction::ExportWebsite->value)->count());

        $this->send($job, [
            'websites/acme.example/files.tar.gz' => 'files',
            'websites/acme.example/databases/mariadb-acme_shop.sql.gz' => 'shop',
            'websites/acme.example/databases/mariadb-acme_old.sql.gz' => 'old',
        ]);
        Queue::assertPushed(BuildAccountExport::class);
        AccountExports::build($export->fresh());
        $this->getJson("/api/v1/websites/{$this->website->id}/backup-downloads")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.state', 'ready')->assertJsonPath('data.0.backup.snapshotId', $snapshot->id);

        $link = $this->postJson("/api/v1/exports/{$export->id}/download-link")->assertOk()->assertJsonPath('fileName', 'acme-example-backup-20261129-0300.tar');
        $members = self::untar($this->get($link->json('url'))->assertOk()->streamedContent());
        $this->assertSame(['manifest.json', 'account.json', 'README.txt', 'websites/acme.example/databases/mariadb-acme_old.sql.gz', 'websites/acme.example/databases/mariadb-acme_shop.sql.gz', 'websites/acme.example/files.tar.gz'], array_keys($members));
        $this->assertStringStartsWith('This archive is a backup of the website "acme.example" from 2026-11-29T03:00:12+00:00 from a Cloudfactory panel.', $members['README.txt']);
        $account = json_decode($members['account.json'], true);
        $this->assertSame('cloudfactory', $account['source']['panel']);
        $this->assertSame(['website' => 'acme.example', 'snapshot' => $snapshot->id, 'kind' => 'scheduled', 'createdAt' => '2026-11-29T03:00:12+00:00'], $account['source']['backup']);
        // Only the website, with the settings that it has now.
        $this->assertSame(['acme.example'], array_column($account['websites'], 'name'));
        $this->assertSame([[], [], ['domains' => []]], [$account['users'], $account['dnsZones'], $account['mail']]);
        $this->assertSame(['APP_KEY' => 'base64:secret'], $account['websites'][0]['environment']);
        $this->assertSame(['mariadb-1'], array_column($account['databaseServers'], 'name'));
        // The databases of the snapshot. A database that the website has now and that is not
        // in the snapshot has no content. A database of the snapshot that the website does not
        // have now has no server.
        $databases = collect($account['websites'][0]['databases'])->keyBy('name');
        $this->assertSame(['acme_new', 'acme_old', 'acme_shop'], $databases->keys()->all());
        $this->assertNull($databases['acme_new']['content']);
        $this->assertNull($databases['acme_old']['server']);
        $this->assertSame(['path' => 'websites/acme.example/databases/mariadb-acme_old.sql.gz', 'bytes' => 3], $databases['acme_old']['content']);
        $this->assertSame(4, $databases['acme_shop']['content']['bytes']);
        $this->assertSame('websites/acme.example', $account['warnings'][0]['item']);
    }

    public function test_a_backup_of_the_databases_on_a_different_server(): void
    {
        $other = $this->server(['name' => 'db-1']);
        $snapshot = $this->snapshot(['server_id' => $other->id, 'part' => Snapshot::DATABASES, 'databases' => ['postgresql:acme_blog']]);
        $this->owner();

        $made = $this->postJson($this->url($snapshot))->assertStatus(202)->assertJsonPath('files', false)->assertJsonPath('parts.total', 1);
        $job = AgentJob::where('action', AgentAction::ExportWebsite->value)->sole();
        $this->assertSame($other->id, $job->server_id);
        $this->assertSame('', $job->payload['filesPart']);
        $this->assertSame('s3:s3.example.com/bucket/servers/'.$other->id, $job->payload['target']);
        $this->assertSame('websites/acme.example/databases/postgresql-acme_blog.pgdump', AccountExport::findOrFail($made->json('id'))->parts->sole()->path);

        // A backup with only Valkey data has nothing to download.
        $valkey = $this->snapshot(['server_id' => $other->id, 'part' => Snapshot::DATABASES, 'databases' => ['valkey:0']]);
        $this->postJson($this->url($valkey))->assertJsonValidationErrors(['snapshot' => 'This backup has no files and no SQL databases to download.']);
    }

    public function test_who_can_download_a_backup(): void
    {
        $snapshot = $this->snapshot();
        // The archive has the environment variables: the token needs the scope of the exports.
        $this->owner(['backups:read', 'backups:write']);
        $this->postJson($this->url($snapshot))->assertForbidden();
        $this->owner(['exports:read', 'exports:write']);
        $this->postJson($this->url($snapshot))->assertForbidden();
        $this->getJson("/api/v1/websites/{$this->website->id}/backup-downloads")->assertForbidden();
        // A different customer does not see the website.
        $this->actingWith($this->user(Role::Owner, $this->customer(null, ['name' => 'Bolt'])));
        $this->postJson($this->url($snapshot))->assertNotFound();
        // A team member with a list of websites.
        $member = $this->user(Role::Owner, $this->customer);
        $member->forceFill(['team_role' => TeamRole::Collaborator, 'limited_websites' => true])->save();
        $member->websites()->sync([$this->website->id]);
        $this->actingWith($member);
        $this->postJson($this->url($snapshot))->assertForbidden()->assertJsonPath('message', 'A team member with a list of websites cannot download a backup.');
        $this->assertSame(0, AccountExport::count());
    }

    public function test_the_downloads_of_a_website_are_apart_from_the_exports_of_the_account(): void
    {
        config(['cloudfactory.exports.keep' => 2]);
        $this->owner();
        $first = $this->postJson($this->url($this->snapshot()))->assertStatus(202)->json('id');
        // A download in progress does not stop an export of the account.
        $account = $this->postJson('/api/v1/exports', [])->assertStatus(202)->json('id');
        foreach (['abc12346', 'abc12347'] as $id) {
            AccountExport::query()->update(['state' => AccountExport::READY]);
            $this->postJson($this->url($this->snapshot(['restic_id' => $id])))->assertStatus(202);
        }

        // The panel keeps the newest 2 downloads of the website, and the export of the account.
        $this->assertNull(AccountExport::find($first));
        $this->assertNotNull(AccountExport::find($account));
        $this->assertSame(2, AccountExport::whereNotNull('snapshot_id')->count());
        $this->getJson('/api/v1/exports')->assertJsonCount(3, 'data');
    }
}
