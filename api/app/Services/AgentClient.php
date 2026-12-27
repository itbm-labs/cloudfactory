<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Http\Controllers\Api\BackupController;
use App\Models\AgentJob;
use App\Models\GitSource;
use App\Models\Server;
use App\Models\Website;
use App\Services\Backups\BackupDownloads;
use App\Services\Backups\PanelBackups;
use App\Services\Certificates\Certificates;
use App\Services\Dns\Secondaries;
use App\Services\Dns\Zones;
use App\Services\Git\GitHubApp;
use App\Services\Git\GitHubException;
use App\Services\Packs\Packs;
use App\Services\Projects\Variables;
use App\Services\Secrets\Secrets;
use App\Services\Storage\StorageKeys;
use App\Services\Storage\StorageWebsites;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Calls the agent on a server. The agent serves gRPC and the Connect protocol on the same port.
 * The panel uses the Connect protocol: an HTTP POST with a JSON body, over mutual TLS.
 */
class AgentClient
{
    public const SERVICE = 'cloudfactory.agent.v1.AgentService';

    /**
     * Sends a job to the agent. The agent accepts the job and runs it. It reports progress to the panel.
     *
     * @throws ConnectionException
     * @throws RequestException
     * @throws GitHubException when the panel cannot get the token of a deploy from GitHub
     */
    public function send(AgentJob $job): void
    {
        $server = $job->server;
        $payload = array_diff_key($job->payload, ['previousPrivateKey' => true, 'previousKeyPasswordCurrent' => true, 'restorePrivateKey' => true]);
        // One time limit for all reads of the secret managers of this send.
        $secrets = app(Secrets::class);

        self::connection($server)
            ->acceptJson()
            ->withHeaders(['Connect-Protocol-Version' => '1'])
            ->post('/'.self::SERVICE.'/'.$job->action->value, [
                'jobId' => $job->id,
                ...self::withWebsiteValues($job, $payload, $secrets),
                // The pages of the brand and the maintenance mode, with their current values.
                ...WebsiteEdge::forJob($job),
                // The secrets of a mail cluster are not in the job.
                ...MailClusters::secretsFor($job),
                ...Mail::keyFileFor($job),
                ...MailSettings::passwordFor($job),
                ...Zones::keysFor($job),
                // The secondary DNS servers and their TSIG secrets are not in the job either.
                ...Secondaries::forAgent($job),
                // The S3 keys of a storage instance, with their secret keys, are not in the job.
                ...StorageKeys::forAgent($job),
                // The credentials of the object storage and the password of the repository are not
                // in the job. The panel adds the current values each time that it sends the job.
                // Second audit, finding F08: a server with its own key gets that key only.
                // The mesh state has the secret key of each pair of servers. It is not in the job:
                // the panel adds the current state each time that it sends the job.
                ...($job->action === AgentAction::SetMesh ? ['mesh' => Mesh::stateFor($server)] : []),
                // The packs are not in the job either: the agent gets the packs that the panel
                // has when it sends the job, also for a job that waited in the queue.
                ...($job->action === AgentAction::SetPacks ? ['packs' => Packs::forAgent()] : []),
                // The certificates from the panel and their private keys are not in the job. The
                // agent gets the certificates that the server must have when the panel sends the job.
                ...($job->action === AgentAction::SetCertificates ? ['certificates' => app(Certificates::class)->forAgent($server)] : []),
                // G04: a job of a recovery reads the repository of the lost server.
                ...($job->action->usesBackupRepository() ? ['credentials' => (object) [
                    ...BackupController::credentialsFor($repository = ServerRecoveries::repositoryOf($job) ?? $server),
                    'RESTIC_PASSWORD' => $repository->backupPassword(),
                ]] : []),
                // G05: a backup of the panel gets the shared key, and no password.
                ...PanelBackups::credentialsFor($job),
                // G18: the download of a backup reads the repository of its server.
                ...BackupDownloads::credentialsFor($job, $server),
                ...($job->action === AgentAction::Deploy ? self::deploySecrets($job, $secrets) : []),
                // The ticket of the terminal relay is not in the job either.
                ...($job->action === AgentAction::OpenTerminal ? TerminalTickets::forAgent($job, $server) : []),
            ])
            ->throw();
    }

    /**
     * The environment variables and the protection of the website of a job. They are not in
     * the job: the variables can have secrets, for example the password of a database, and the
     * protection has the password hashes of the protected paths. The panel adds the current
     * values each time that it sends a job with the website, as for the secrets of a deploy.
     * Thus a job that waited in the queue does not undo a later change.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function withWebsiteValues(AgentJob $job, array $payload, Secrets $secrets): array
    {
        if ($job->action === AgentAction::SetWebsiteSecurity && $job->website_id) {
            $website = Website::whereKey($job->website_id)->first();

            return $payload + ['security' => $website ? WebsiteSecurity::forAgent($website) : null];
        }
        if (! is_array($payload['website'] ?? null) || ! $job->website_id || ($payload['website']['id'] ?? null) !== $job->website_id) {
            return $payload;
        }
        $website = Website::whereKey($job->website_id)->first();
        // The variables of the project of the website, of its environment and of the website,
        // with the values of the references to secret managers. The S3 variables of the storage
        // of the website come last, so that they replace a variable with the same name.
        $variables = $website ? [...Variables::forAgent($website, $secrets), ...StorageWebsites::variablesFor($website)] : [];
        if ($variables) {
            $payload['website']['environment'] = (object) $variables;
        }
        $security = $website ? WebsiteSecurity::forAgent($website) : null;
        if ($security !== null) {
            $payload['website']['security'] = $security;
        }
        if ($website) {
            $payload['website']['edge'] = WebsiteEdge::forAgent($website);
        }
        // The sign-in to the registry of a container image of the customer.
        $payload['website'] = ContainerImages::withLogin($website, $payload['website']);

        return $payload;
    }

    /**
     * The private SSH key and the secrets of a deploy. They are not in the job: the panel adds
     * the current values each time that it sends the job, as for the backup credentials. A
     * source with a GitHub account gets a new installation token each time instead of a key.
     *
     * @return array<string, mixed>
     *
     * @throws GitHubException
     */
    private static function deploySecrets(AgentJob $job, Secrets $secrets): array
    {
        $source = GitSource::where('website_id', $job->website_id)->first();
        if (! $source) {
            return [];
        }

        return [
            'deployKey' => self::deployKeyFor($source),
            // With the values of the references to secret managers (docs/secret-managers.md).
            'secrets' => (object) $secrets->forBuild($source),
            // A short-lived token of the GitHub App that can only read this repository.
            ...($source->usesGitHubApp() ? ['gitToken' => app(GitHubApp::class)->deployToken($source)] : []),
        ];
    }

    /** The private SSH key of a Git source. An "https://" repository is public, so it has no key. */
    public static function deployKeyFor(GitSource $source): string
    {
        return str_starts_with($source->repository, 'https://') ? '' : (string) $source->private_key;
    }

    /**
     * Calls a method of the agent that gives its answer at once and makes no job: the file
     * manager, the logs and the branch checks. Gives the answer as an array. The JSON of the
     * agent has no field with an empty value, and it has each 64-bit number as text.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws AgentCallException
     */
    public function call(Server $server, string $method, array $payload, int $timeout = 75): array
    {
        try {
            $response = self::connection($server)
                ->timeout($timeout)
                ->acceptJson()
                ->withHeaders(['Connect-Protocol-Version' => '1'])
                ->post('/'.self::SERVICE.'/'.$method, $payload);
        } catch (ConnectionException|\RuntimeException $e) {
            throw new AgentCallException('unavailable', 'The panel cannot connect to the server of this website. Try again later.');
        }
        if ($response->successful()) {
            return (array) $response->json();
        }
        // A method that the agent does not have gives status 404 with no Connect error.
        $code = $response->json('code');

        throw new AgentCallException(is_string($code) ? $code : ($response->status() === 404 ? 'unimplemented' : 'unknown'), (string) $response->json('message'));
    }

    /** A request to the agent of a server, with the certificate of the panel (mutual TLS). */
    private static function connection(Server $server): PendingRequest
    {
        $config = config('cloudfactory.agent');

        return Http::baseUrl($server->agent_url)
            ->timeout($config['timeout'])
            ->connectTimeout($config['connect_timeout'] ?? 3)
            ->withOptions([
                'cert' => $config['client_certificate'],
                'ssl_key' => $config['client_key'],
                // Trust only the certificate that this agent sent when it joined.
                'verify' => self::trustFile($server),
                // Adversarial review, finding A3-07: the panel does not follow a redirect
                // from an agent to a different address.
                'allow_redirects' => false,
            ]);
    }

    /**
     * Tests the connection to the agent of a server, and records the result on the server. The
     * agent answers a plain request with "not found": each answer shows that the address, the
     * port and the two certificates are correct. Gives the reason of a failure, or null.
     */
    public function check(Server $server): ?string
    {
        try {
            self::connection($server)->get('/');
            $reason = null;
        } catch (ConnectionException $e) {
            $reason = self::reason($e);
        } catch (\RuntimeException $e) {
            $reason = $e->getMessage();
        }
        self::record($server, $reason);

        return $reason;
    }

    /** Records the result of a connection on the server. The server page shows a failure. */
    public static function record(Server $server, ?string $reason): void
    {
        $server->update(['connection_error' => $reason === null ? null : mb_substr($reason, 0, 500), 'connection_checked_at' => now()]);
    }

    /**
     * The reason of a failed connection, with no address of a documentation page. For example:
     * "Could not resolve host: web2" from "cURL error 6: Could not resolve host: web2 (see
     * https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://web2:7443/".
     */
    public static function reason(\Throwable $e): string
    {
        $text = preg_replace('/^cURL error \d+: /', '', $e->getMessage());
        $text = preg_replace('/ \(see https?:\/\/\S+\)( for \S+)?$/', '', (string) $text);

        return trim((string) $text) ?: 'The connection failed.';
    }

    /** Writes the certificate of the agent to a file for cURL, once. */
    public static function trustFile(Server $server): string
    {
        if (! $server->certificate_pem) {
            throw new \RuntimeException("The server {$server->name} has no agent certificate. Join it again.");
        }
        $dir = config('cloudfactory.agent.certificates');
        $path = $dir.'/'.$server->id.'-'.substr($server->certificate_fingerprint, 0, 16).'.crt';
        if (! is_file($path)) {
            if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw new \RuntimeException("The panel could not create the certificate directory {$dir}.");
            }
            $tmp = tempnam($dir, 'cert-');
            if ($tmp === false) {
                throw new \RuntimeException("The panel could not write the certificate for {$server->name}.");
            }
            chmod($tmp, 0600);
            file_put_contents($tmp, $server->certificate_pem);
            if (! @rename($tmp, $path)) {
                @unlink($tmp);
            }
        }

        return $path;
    }
}
