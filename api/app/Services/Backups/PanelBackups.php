<?php

namespace App\Services\Backups;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Http\Controllers\Api\BackupController;
use App\Models\AgentJob;
use App\Models\PanelSnapshot;
use App\Models\Server;
use App\Services\JobDispatcher;

/**
 * G05: the encrypted backups of the panel.
 *
 * The agent of the panel server makes a backup of the panel database, the settings, the
 * certificates and the identity of its agent (agent/internal/actions/panelbackup.go). The
 * backup goes to "<target>/panel" with the shared key of the backup storage. The recovery key
 * of the panel server encrypts the repository. Only root on the panel server can read the
 * key, and the panel does not have it. Thus a person who gets a copy of the panel database
 * or the storage key cannot read the panel backups.
 *
 * The nightly job makes a scheduled backup (RunBackups), the installer makes a backup before
 * an update ("cf-agent panel backup --kind update"), an update from the panel makes one
 * (App\Services\PanelUpdates), and an administrator can make one at any time.
 * "cf-agent panel restore" puts a backup back (docs/installation.md).
 */
final class PanelBackups
{
    /** The kinds of panel backups. */
    public const KINDS = ['manual', 'scheduled', 'update'];

    /** The panel server: the server of the agent that runs next to the panel. */
    public static function server(): ?Server
    {
        return Server::where('local', true)->first();
    }

    /**
     * Why the panel cannot make a backup now, or null. The panel backups use the shared key of
     * the backup storage: the key of one server has access only to the repository of that
     * server.
     */
    public static function unavailable(): ?string
    {
        if (! BackupController::hasTarget()) {
            return 'No backup target is set.';
        }
        if (! self::server()) {
            return 'The panel has no agent on its own server.';
        }
        $target = (string) (BackupController::policy()['target'] ?? '');
        if (BackupController::credentials() === [] && ! str_starts_with($target, 'rest:')) {
            return 'The panel backups use the shared key of the backup storage. Set the shared key.';
        }

        return null;
    }

    /** The retention of the panel backups of one kind. */
    public static function retention(string $kind): array
    {
        $policy = BackupController::policy();

        return $kind === 'scheduled'
            ? ['daily' => (int) $policy['daily'], 'weekly' => (int) $policy['weekly'], 'monthly' => (int) $policy['monthly']]
            : ['last' => BackupController::manualBackups()];
    }

    /** Starts a backup of the panel on the panel server. The caller checks unavailable(). */
    public static function start(JobDispatcher $jobs, string $kind, string $title): AgentJob
    {
        return $jobs->dispatch(self::server(), AgentAction::BackupPanel, [
            'kind' => $kind,
            'target' => BackupController::panelRepository(),
            'retention' => self::retention($kind),
        ], $title);
    }

    /** True when a backup of the panel is queued or runs. */
    public static function busy(): bool
    {
        return AgentJob::where('action', AgentAction::BackupPanel->value)
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->exists();
    }

    /**
     * The credentials of the backup storage for a backup of the panel. They are not in the
     * job: the panel adds the current shared key each time that it sends the job. The job has
     * no password: the recovery key of the panel server is the password.
     *
     * @return array<string, object>
     */
    public static function credentialsFor(AgentJob $job): array
    {
        return $job->action === AgentAction::BackupPanel ? ['credentials' => (object) BackupController::credentials()] : [];
    }

    /**
     * Records a new backup of the panel, and removes the records of the backups that the
     * retention removed.
     *
     * @param  list<string>  $forgotten
     */
    public static function record(string $kind, string $resticId, int $sizeBytes, array $forgotten, string $target): bool
    {
        if (! in_array($kind, self::KINDS, true) || ! preg_match('/^[0-9a-f]{8,64}$/', $resticId)) {
            return false;
        }
        PanelSnapshot::updateOrCreate(['restic_id' => $resticId], ['kind' => $kind, 'size_bytes' => max(0, $sizeBytes), 'target' => $target]);
        $forgotten = array_values(array_filter($forgotten, fn ($id) => is_string($id) && preg_match('/^[0-9a-f]{8,64}$/', $id)));
        if ($forgotten) {
            PanelSnapshot::where('target', $target)->whereIn('restic_id', $forgotten)->delete();
        }

        return true;
    }

    /** The values of a backup for the API. */
    public static function present(PanelSnapshot $snapshot): array
    {
        return [
            'id' => $snapshot->id,
            'kind' => $snapshot->kind,
            'resticId' => $snapshot->restic_id,
            'sizeBytes' => $snapshot->size_bytes,
            'target' => $snapshot->target,
            'createdAt' => $snapshot->created_at?->toIso8601String(),
        ];
    }
}
