<?php

namespace App\Services\Storage;

use App\Enums\ServerRole;
use App\Models\Domain;
use App\Models\MailCluster;
use App\Models\MailDomain;
use App\Models\Plugin;
use App\Models\Server;
use App\Models\StorageInstance;
use App\Models\Website;
use App\Services\DomainPolicy;
use Illuminate\Validation\ValidationException;

/**
 * The storage servers (docs/storage.md): the servers with the role "storage". Each one has one
 * public host name for the S3 API. The edge proxy of the server gets the TLS certificate of
 * the name, and sends each request to the storage instance of the customer that owns the
 * bucket.
 */
class StorageServers
{
    /** The optional feature of an agent that can operate storage instances. */
    public const FEATURE = 'storage';

    /** The storage block of a server in the API. Null until an administrator sets up storage. */
    public static function present(Server $s): ?array
    {
        if ($s->storage_hostname === null) {
            return null;
        }

        return [
            'hostname' => $s->storage_hostname,
            // "starting", "running" or "failed".
            'status' => $s->storage_status,
            'instances' => StorageInstance::where('server_id', $s->id)->count(),
        ];
    }

    /** The host names of the S3 endpoints of all storage servers. */
    public static function hostnames(): array
    {
        return Server::whereNotNull('storage_hostname')->pluck('storage_hostname')->map(fn ($h) => strtolower((string) $h))->all();
    }

    /** True when a storage server has the host name for its S3 endpoint. */
    public static function uses(string $hostname): bool
    {
        return Server::where('storage_hostname', strtolower($hostname))->exists();
    }

    /**
     * The S3 endpoint of a storage server needs a host name that nothing else in the panel
     * uses: a different storage server, a mail server, a mail cluster, the panel, the panel of
     * a reseller, a plugin, a website or a domain.
     *
     * @throws ValidationException
     */
    public static function refuseUsedHostname(Server $server, string $hostname): void
    {
        $policy = new DomainPolicy;
        $used = Server::where('id', '!=', $server->id)->where('storage_hostname', $hostname)->exists()
            || Server::where('mail_hostname', $hostname)->exists() || MailCluster::where('hostname', $hostname)->exists()
            || $hostname === strtolower((string) config('cloudfactory.panel_domain')) || in_array($hostname, $policy->brandDomains(), true)
            || Plugin::where('host', $hostname)->exists() || Website::where('name', $hostname)->exists()
            || Domain::where('name', $hostname)->exists() || MailDomain::where('name', $hostname)->exists();
        if ($used) {
            throw ValidationException::withMessages(['hostname' => 'This name is in use.']);
        }
    }

    /**
     * True when the server can get a new storage instance. A server that does not answer
     * cannot: its jobs wait, and a lost server keeps its storage status (ServerRecoveries).
     */
    public static function ready(Server $s): bool
    {
        return in_array(ServerRole::Storage->value, $s->roles ?? [], true)
            && $s->storage_hostname !== null && $s->storage_status === 'running'
            && $s->hasAgentFeature(self::FEATURE) && ! in_array($s->state, Server::DOWN, true);
    }

    /** @throws ValidationException */
    public static function checkReady(Server $s, string $field): void
    {
        $message = match (true) {
            ! in_array(ServerRole::Storage->value, $s->roles ?? [], true) => "The server {$s->name} does not have the storage role.",
            ! $s->hasAgentFeature(self::FEATURE) => "The agent on the server {$s->name} did not report that it can operate storage instances. Update the agent of the server, then try again.",
            $s->storage_status !== 'running' => "Storage on the server {$s->name} is not ready. Set up storage on the server, or wait until the setup is complete.",
            $s->state === 'lost' => "The server {$s->name} is lost. Select a different storage server.",
            $s->state === 'offline' => "The server {$s->name} does not answer. Wait until it reports again.",
            default => null,
        };
        if ($message !== null) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    /**
     * A server keeps the storage role while it has storage instances: the data of the
     * customers is on it.
     *
     * @param  list<string>|null  $roles  The new roles of the server, or null for no change.
     *
     * @throws ValidationException
     */
    public static function refuseRoleRemoval(Server $s, ?array $roles): void
    {
        if ($roles !== null && ! in_array(ServerRole::Storage->value, $roles, true) && StorageInstance::where('server_id', $s->id)->exists()) {
            throw ValidationException::withMessages(['roles' => 'This server has storage instances. Remove the storage instances before you remove the storage role.']);
        }
    }

    /** @throws ValidationException */
    public static function refuseRemoval(Server $s): void
    {
        $count = StorageInstance::where('server_id', $s->id)->count();
        if ($count > 0) {
            throw ValidationException::withMessages(['server' => "This server has {$count} ".($count === 1 ? 'storage instance' : 'storage instances').'. Remove the storage instances first.']);
        }
    }
}
