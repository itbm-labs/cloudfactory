<?php

namespace App\Services\Storage;

use App\Enums\AgentAction;
use App\Models\AgentJob;
use App\Models\StorageInstance;

/**
 * The result of a storage job for the records of the panel (JobOutcome). The caller holds the
 * transaction of the job.
 */
class StorageOutcome
{
    /** The prefix of the reference of the jobs of a storage instance. */
    public const REF = 'storage-instance:';

    public static function jobFinished(AgentJob $job, bool $succeeded): void
    {
        $p = $job->payload ?? [];
        match ($job->action) {
            AgentAction::SetStorageServer => self::serverFinished($job, $succeeded, $p),
            AgentAction::SetStorageInstance => self::instanceSet($job, $succeeded, $p),
            AgentAction::DeleteStorageInstance => self::instanceRemoved($job, $succeeded, $p),
            default => null,
        };
    }

    /**
     * Storage operates with the new host name. When a change of the host name fails in its
     * first step, the agent changed nothing: storage operates with the old name, if it
     * operated before the change. From the second step, the agent and the edge proxy have the
     * new name, so the panel keeps it with the status "failed".
     *
     * @param  array<string, mixed>  $p
     */
    private static function serverFinished(AgentJob $job, bool $succeeded, array $p): void
    {
        $server = $job->server;
        if ($succeeded) {
            $server->update(['storage_status' => 'running']);

            return;
        }
        $previous = $p['previous'] ?? [];
        $back = $job->step < 1 && ($previous['status'] ?? null) === 'running' && ($previous['hostname'] ?? null) !== null
            && $previous['hostname'] !== $server->storage_hostname && ! StorageInstance::where('server_id', $server->id)->exists();
        $server->update($back ? ['storage_hostname' => $previous['hostname'], 'storage_status' => 'running'] : ['storage_status' => 'failed']);
    }

    /** @param  array<string, mixed>  $p */
    private static function instanceSet(AgentJob $job, bool $succeeded, array $p): void
    {
        $instance = self::instanceOf($job);
        if (! $instance || $instance->status === StorageInstance::REMOVING) {
            return;
        }
        if ($succeeded) {
            $instance->update(['status' => StorageInstance::RUNNING]);

            return;
        }
        // A new storage instance is possibly not on the server. A change of the limits that
        // failed keeps the old limits: for example, the agent does not make a disk smaller
        // than the data on it.
        if ($p['create'] ?? false) {
            $instance->update(['status' => StorageInstance::FAILED]);
        } elseif (is_array($p['previous']['limits'] ?? null)) {
            $instance->update(['limits' => $p['previous']['limits']]);
        }
    }

    /** @param  array<string, mixed>  $p */
    private static function instanceRemoved(AgentJob $job, bool $succeeded, array $p): void
    {
        $instance = self::instanceOf($job);
        if (! $instance || $instance->status !== StorageInstance::REMOVING) {
            return;
        }
        $succeeded
            ? $instance->delete()
            : $instance->update(['status' => is_string($p['previousStatus'] ?? null) ? $p['previousStatus'] : StorageInstance::FAILED]);
    }

    private static function instanceOf(AgentJob $job): ?StorageInstance
    {
        $id = str_starts_with((string) $job->ref, self::REF) ? substr((string) $job->ref, strlen(self::REF)) : '';

        return $id === '' ? null : StorageInstance::where('server_id', $job->server_id)->find($id);
    }
}
