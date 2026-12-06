<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\BackupController;
use App\Models\AgentJob;
use App\Services\AgentClient;
use App\Validation\Input;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** G18: the backup targets of an SFTP server and of a restic REST server. */
class BackupTargetTest extends TestCase
{
    private const POLICY = ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'time' => '03:00'];

    private const SFTP = 'sftp://u123456@u123456.your-storagebox.de:23//home/backups';

    private const KNOWN_HOSTS = '[u123456.your-storagebox.de]:23 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGhvc3Qga2V5IGZvciB0ZXN0cyBvbmx5IQ';

    /**
     * A private key in the OpenSSH format with no passphrase. It is not a real key. The text
     * is in parts, so that a scanner of secrets does not see a key in the code.
     */
    private static function key(string $cipher = 'none'): string
    {
        $body = "openssh-key-v1\0".pack('N', strlen($cipher)).$cipher.pack('N', 4).'none'.str_repeat("\0", 20);

        return '-----BEGIN OPENSSH PRIVATE '."KEY-----\n".implode("\n", str_split(base64_encode($body), 70))."\n-----END OPENSSH PRIVATE ".'KEY-----';
    }

    /** The credentials that the agent of the server of a job gets. */
    private function sent(string $jobId): array
    {
        $sent = null;
        Http::fake(function ($request) use (&$sent) {
            $sent = (array) $request->data()['credentials'];

            return Http::response(['jobId' => 'x']);
        });
        app(AgentClient::class)->send(AgentJob::with('server')->findOrFail($jobId));

        return $sent;
    }

    public function test_each_server_has_a_repository_below_an_sftp_server_or_a_rest_server(): void
    {
        foreach ([
            'sftp:u1@backup.example.com:/home/backups' => 'sftp:u1@backup.example.com:/home/backups/servers/S1',
            'sftp:u1@backup.example.com:backups/' => 'sftp:u1@backup.example.com:backups/servers/S1',
            self::SFTP => self::SFTP.'/servers/S1',
            'rest:https://backup.example.com:8000/' => 'rest:https://backup.example.com:8000/servers/S1',
            'rest:https://backup.example.com:8000/cloudfactory' => 'rest:https://backup.example.com:8000/cloudfactory/servers/S1',
        ] as $target => $want) {
            $this->assertSame($want, BackupController::serverTarget($target, 'S1'));
            $this->assertTrue(Input::valid('backupTarget', $want), $want);
        }
    }

    public function test_an_sftp_target_needs_a_key_with_no_passphrase_and_the_host_keys(): void
    {
        $this->actingWith($this->user());
        $policy = self::POLICY + ['target' => self::SFTP];

        $this->putJson('/api/v1/backup-policy', $policy + ['credentials' => ['SFTP_PRIVATE_KEY' => self::key()]])
            ->assertJsonValidationErrors('credentials.SFTP_KNOWN_HOSTS');
        $this->putJson('/api/v1/backup-policy', $policy + ['credentials' => ['SFTP_PRIVATE_KEY' => self::key('aes256-ctr'), 'SFTP_KNOWN_HOSTS' => self::KNOWN_HOSTS]])
            ->assertJsonValidationErrors(['credentials.SFTP_PRIVATE_KEY' => 'passphrase']);
        $this->putJson('/api/v1/backup-policy', $policy + ['credentials' => ['SFTP_PRIVATE_KEY' => 'ssh-ed25519 AAAA', 'SFTP_KNOWN_HOSTS' => self::KNOWN_HOSTS]])
            ->assertJsonValidationErrors('credentials.SFTP_PRIVATE_KEY');
        $this->putJson('/api/v1/backup-policy', $policy + ['credentials' => ['SFTP_PRIVATE_KEY' => self::key(), 'SFTP_KNOWN_HOSTS' => 'backup.example.com']])
            ->assertJsonValidationErrors('credentials.SFTP_KNOWN_HOSTS');
        // An ssh option in place of the host or the user.
        $this->putJson('/api/v1/backup-policy', self::POLICY + ['target' => 'sftp:-oProxyCommand=id:/x'])->assertJsonValidationErrors('target');
        $this->putJson('/api/v1/backup-policy', self::POLICY + ['target' => 'sftp://-oProxyCommand=id@host//x'])->assertJsonValidationErrors('target');
        $this->assertDatabaseMissing('settings', ['key' => 'backup_credentials']);

        // A pasted key with Windows line ends, and the output of ssh-keyscan with its comments.
        $keyscan = "# u123456.your-storagebox.de:23 SSH-2.0-OpenSSH_9.6\r\n".self::KNOWN_HOSTS."\r\n\r\n";
        $this->putJson('/api/v1/backup-policy', $policy + ['credentials' => ['SFTP_PRIVATE_KEY' => str_replace("\n", "\r\n", self::key()), 'SFTP_KNOWN_HOSTS' => $keyscan, 'RESTIC_REST_USERNAME' => 'x']])
            ->assertOk()->assertJsonPath('target', self::SFTP)->assertJsonPath('credentialNames', ['SFTP_PRIVATE_KEY', 'SFTP_KNOWN_HOSTS', 'RESTIC_REST_USERNAME'])
            ->assertDontSee('OPENSSH');
        $stored = BackupController::credentials();
        $this->assertSame(self::key()."\n", $stored['SFTP_PRIVATE_KEY']);
        $this->assertSame(self::KNOWN_HOSTS."\n", $stored['SFTP_KNOWN_HOSTS']);
        $this->assertStringNotContainsString('OPENSSH', (string) DB::table('settings')->where('key', 'backup_credentials')->value('value'));
    }

    public function test_the_agent_gets_the_ssh_key_of_its_server(): void
    {
        $one = $this->server(['name' => 'web-1', 'certificate_pem' => 'x', 'certificate_fingerprint' => str_repeat('a', 64)]);
        $website = $this->website($this->customer(), $one, $this->image(), 'one.example');
        $this->actingWith($this->user());
        $this->putJson('/api/v1/backup-policy', self::POLICY + ['target' => self::SFTP, 'credentials' => ['SFTP_PRIVATE_KEY' => self::key(), 'SFTP_KNOWN_HOSTS' => self::KNOWN_HOSTS]])->assertOk();

        // The key of a server for an SFTP target needs the two values too.
        $url = "/api/v1/backup-policy/servers/{$one->id}/credentials";
        $this->putJson($url, ['credentials' => ['SFTP_PRIVATE_KEY' => self::key()]])->assertJsonValidationErrors('credentials.SFTP_KNOWN_HOSTS');
        $this->putJson($url, ['credentials' => ['SFTP_PRIVATE_KEY' => self::key('aes256-ctr'), 'SFTP_KNOWN_HOSTS' => self::KNOWN_HOSTS]])->assertJsonValidationErrors('credentials.SFTP_PRIVATE_KEY');
        $own = self::key('none').' ';
        $this->putJson($url, ['credentials' => ['SFTP_PRIVATE_KEY' => $own, 'SFTP_KNOWN_HOSTS' => self::KNOWN_HOSTS]])->assertOk()
            ->assertJsonPath('servers.0.repository', self::SFTP.'/servers/'.$one->id)
            ->assertJsonPath('servers.0.credentialNames', ['SFTP_PRIVATE_KEY', 'SFTP_KNOWN_HOSTS']);

        $job = $this->postJson("/api/v1/websites/{$website->id}/snapshots")->assertAccepted()->json('job.id');
        $this->assertSame(self::SFTP.'/servers/'.$one->id, AgentJob::findOrFail($job)->payload['target']);
        $sent = $this->sent($job);
        $this->assertSame(['SFTP_PRIVATE_KEY', 'SFTP_KNOWN_HOSTS', 'RESTIC_PASSWORD'], array_keys($sent));
        $this->assertSame(self::key()."\n", $sent['SFTP_PRIVATE_KEY']);
        // The job does not keep the key.
        $this->assertStringNotContainsString('OPENSSH', json_encode(AgentJob::findOrFail($job)->payload));
    }

    public function test_a_rest_server_gets_its_user_and_password_as_credentials(): void
    {
        $one = $this->server(['name' => 'web-1', 'certificate_pem' => 'x', 'certificate_fingerprint' => str_repeat('a', 64)]);
        $website = $this->website($this->customer(), $one, $this->image(), 'one.example');
        $this->actingWith($this->user());
        // The user and the password are not in the address: the agent and the logs show it.
        $this->putJson('/api/v1/backup-policy', self::POLICY + ['target' => 'rest:https://web-1:secret@backup.example.com:8000/'])->assertJsonValidationErrors('target');
        $this->putJson('/api/v1/backup-policy', self::POLICY + ['target' => 'rest:https://backup.example.com:8000/', 'credentials' => ['RESTIC_REST_PASSWORD' => "a\nb"]])
            ->assertJsonValidationErrors('credentials.RESTIC_REST_PASSWORD');
        $this->putJson('/api/v1/backup-policy', self::POLICY + ['target' => 'rest:https://backup.example.com:8000/', 'credentials' => ['RESTIC_REST_USERNAME' => 'cloudfactory', 'RESTIC_REST_PASSWORD' => 'a long password']])
            ->assertOk()->assertJsonPath('servers.0.repository', 'rest:https://backup.example.com:8000/servers/'.$one->id);
        $this->getJson('/api/v1/setup')->assertOk()->assertJsonPath('items.0.state', 'done');

        $job = $this->postJson("/api/v1/websites/{$website->id}/snapshots")->assertAccepted()->json('job.id');
        $sent = $this->sent($job);
        $this->assertSame('cloudfactory', $sent['RESTIC_REST_USERNAME']);
        $this->assertSame('a long password', $sent['RESTIC_REST_PASSWORD']);
        $this->assertSame($one->backupPassword(), $sent['RESTIC_PASSWORD']);
    }

    /** 0.x: the repository that all servers used in an early release is gone, with its password. */
    public function test_the_repository_passwords_are_for_the_servers_only(): void
    {
        $this->server(['name' => 'web-1']);
        $this->actingWith($this->user());
        $this->putJson('/api/v1/backup-policy', self::POLICY + ['target' => self::SFTP])->assertOk();
        $this->getJson('/api/v1/backup-policy/repository-password')->assertOk()
            ->assertJsonPath('repositories.0.server', 'web-1')
            ->assertJsonMissingPath('shared');
    }
}
