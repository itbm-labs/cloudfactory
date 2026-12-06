<?php

namespace Tests\Feature;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Jobs\ReportCommitStatus;
use App\Jobs\SendJobToAgent;
use App\Models\AgentJob;
use App\Models\GitHubApp as GitHubAppRecord;
use App\Models\StorageInstance;
use App\Services\AgentClient;
use App\Services\Git\GitHubApp;
use App\Services\JobOutcome;
use App\Services\Totp;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Support\GitHub;
use Tests\TestCase;

/**
 * Each secret that the panel keeps is encrypted or hashed in the database (docs/security.md).
 * The test makes each kind of secret, then reads each row of each table and looks for the
 * secret as plain text.
 */
class SecretsAtRestTest extends TestCase
{
    use GitHub;

    public function test_no_secret_is_in_the_database_as_plain_text(): void
    {
        config(['session.driver' => 'database']);
        $website = $this->website($this->customer(), $this->server(), $this->image());
        $user = $this->user();
        $password = 'Correct-Horse-Battery-77';
        $user->forceFill(['password' => $password])->save();
        $secrets = [$password];

        // A sign-in token, and a TOTP secret.
        $session = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => $password])->assertOk()->json('token');
        $secrets[] = explode('|', $session, 2)[1];
        $auth = fn () => $this->withToken($session);
        $totp = $auth()->postJson('/api/v1/me/totp/setup')->assertOk()->json('secret');
        $secrets[] = $totp;
        $this->assertSecretsNotInTheDatabase($secrets, 'with a TOTP setup that is not complete');
        $auth()->postJson('/api/v1/me/totp/enable', ['password' => $password, 'code' => Totp::code($totp)])->assertNoContent();

        // An API token.
        $token = $auth()->postJson('/api/v1/tokens', ['name' => 'CI', 'scopes' => ['websites:read'], 'expiresInDays' => 30, 'password' => $password, 'totp' => Totp::code($totp, time() + 30)])
            ->assertCreated()->json('token');
        $secrets[] = explode('|', $token, 2)[1];

        // The credentials of the backup storage.
        $auth()->putJson('/api/v1/backup-policy', [
            'daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00', 'target' => 's3:s3.amazonaws.com/backups',
            'credentials' => ['AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLEKEYID0001', 'AWS_SECRET_ACCESS_KEY' => 'wJalrXUtnFEMI-secret-access-key-0001'],
        ])->assertOk();
        $secrets[] = 'AKIAEXAMPLEKEYID0001';
        $secrets[] = 'wJalrXUtnFEMI-secret-access-key-0001';
        // The key of one server for the object storage (second audit, finding F08).
        $auth()->putJson("/api/v1/backup-policy/servers/{$website->server_id}/credentials", [
            'credentials' => ['AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLEKEYID0002', 'AWS_SECRET_ACCESS_KEY' => 'wJalrXUtnFEMI-secret-access-key-0002'],
        ])->assertOk();
        $secrets[] = 'AKIAEXAMPLEKEYID0002';
        $secrets[] = 'wJalrXUtnFEMI-secret-access-key-0002';

        // The secret key of an S3 key of a customer.
        $storage = StorageInstance::create([
            'customer_id' => $website->customer_id, 'server_id' => $website->server_id, 'port' => StorageInstance::FIRST_PORT,
            'limits' => ['vcpus' => 1, 'memoryBytes' => 512 * 1024 ** 2, 'diskBytes' => 1024 ** 3], 'status' => StorageInstance::RUNNING,
        ]);
        $secrets[] = $auth()->postJson('/api/v1/storage-keys', ['name' => 'Uploads', 'storageInstanceId' => $storage->id, 'grants' => []])->assertAccepted()->json('secretKey');

        // Database passwords. The jobs that carry them are not finished yet.
        $database = $auth()->postJson("/api/v1/websites/{$website->id}/databases", ['engine' => 'mariadb', 'name' => 'shop'])->assertAccepted();
        $secrets[] = $database->json('password');
        $dbUser = $auth()->postJson("/api/v1/websites/{$website->id}/database-users", ['engine' => 'mariadb', 'name' => 'report'])->assertAccepted();
        $secrets[] = $dbUser->json('password');
        $this->assertSecretsNotInTheDatabase($secrets, 'while the jobs wait for the agent');

        // When the jobs are finished, the panel removes the passwords from the job data.
        foreach ([$database->json('job.id'), $dbUser->json('job.id')] as $id) {
            app(JobOutcome::class)->finish(AgentJob::findOrFail($id), JobState::Succeeded, null, []);
        }
        foreach (AgentJob::all() as $job) {
            $this->assertStringNotContainsString($database->json('password'), json_encode($job->payload));
            $this->assertStringNotContainsString($dbUser->json('password'), json_encode($job->payload));
        }
        $this->assertSecretsNotInTheDatabase($secrets, 'after the jobs');

        // The GitHub App: its keys from the manifest conversion, the installation tokens that the
        // panel keeps in the cache (here the database), and the token of a deploy.
        config(['cache.default' => 'database', 'cloudfactory.agent.certificates' => sys_get_temp_dir().'/cloudfactory-test-pki']);
        $website->server->update(['certificate_pem' => 'test', 'certificate_fingerprint' => str_repeat('ab', 32)]);
        parse_str((string) parse_url($auth()->postJson('/api/v1/github/app/manifest', ['name' => 'Cloudfactory'])->assertOk()->json('url'), PHP_URL_QUERY), $query);
        $this->fakeGitHub([
            'https://api.github.com/app-manifests/a1b2c3/conversions' => Http::response([
                'id' => self::APP_ID, 'slug' => 'cloudfactory', 'name' => 'Cloudfactory', 'owner' => ['login' => 'acme-hosting', 'id' => 99, 'type' => 'Organization'],
                'html_url' => 'https://github.com/apps/cloudfactory', 'client_id' => self::CLIENT_ID, 'client_secret' => self::CLIENT_SECRET,
                'webhook_secret' => self::WEBHOOK_SECRET, 'pem' => self::githubKey(),
                'permissions' => ['contents' => 'read', 'deployments' => 'write', 'metadata' => 'read', 'pull_requests' => 'write', 'statuses' => 'write'], 'events' => ['pull_request', 'push'],
            ], 201),
            'https://web-1.internal:7443/*' => fn (Request $r) => Http::response(['jobId' => $r->data()['jobId'] ?? null]),
        ]);
        $auth()->postJson('/api/v1/github/app/callback', ['code' => 'a1b2c3', 'state' => $query['state']])->assertCreated();
        $lines = array_values(array_filter(explode("\n", self::githubKey()), fn ($line) => strlen($line) === 64));
        array_push($secrets, self::CLIENT_SECRET, self::WEBHOOK_SECRET, $lines[3], $lines[10]);
        $this->githubSource($website, $this->githubInstallation(GitHubAppRecord::sole(), $website->customer));
        $release = $auth()->postJson("/api/v1/websites/{$website->id}/deploy/releases")->assertAccepted()->json('release.id');
        // The commit status and the deployment of the deploy: a token for the branch, a token for
        // the status and a token for the deployment.
        Queue::pushed(ReportCommitStatus::class)->each(fn (ReportCommitStatus $job) => $job->handle(app(GitHubApp::class)));
        $this->assertCount(3, $this->issuedTokens);
        $this->assertGreaterThan(0, DB::table('cache')->where('key', 'like', '%github:token:%')->count());
        $deploy = AgentJob::where(['website_id' => $website->id, 'action' => AgentAction::Deploy])->sole();
        (new SendJobToAgent($deploy->id))->handle(app(AgentClient::class));
        $this->assertCount(4, $this->issuedTokens);
        array_push($secrets, ...$this->issuedTokens);
        $this->assertSecretsNotInTheDatabase($secrets, 'while the deploy runs');
        app(JobOutcome::class)->finish($deploy->fresh(), JobState::Succeeded, null, ['commit' => self::HEAD, 'message' => 'First', 'removed' => []]);
        Queue::pushed(ReportCommitStatus::class)->filter(fn (ReportCommitStatus $job) => $job->event === ReportCommitStatus::FINISHED)
            ->each(fn (ReportCommitStatus $job) => $job->handle(app(GitHubApp::class)));
        $this->assertSame('ready', DB::table('releases')->where('id', $release)->value('state'));
        $this->assertSecretsNotInTheDatabase($secrets, 'after the deploy');
    }

    /** @param  list<string>  $secrets */
    private function assertSecretsNotInTheDatabase(array $secrets, string $when): void
    {
        // The names with no schema, so that the test is the same for SQLite and PostgreSQL.
        $tables = Schema::getTableListing(schemaQualified: false);
        $this->assertContains('settings', $tables);
        foreach ($tables as $table) {
            // The values only: a column can have the name "password".
            $rows = json_encode(DB::table($table)->get()->map(fn ($row) => array_values((array) $row)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            foreach ($secrets as $secret) {
                $this->assertNotEmpty($secret);
                $this->assertStringNotContainsString($secret, $rows, "The table {$table} has a secret as plain text {$when}.");
            }
        }
    }
}
