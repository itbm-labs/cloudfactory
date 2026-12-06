<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\BackupController;
use App\Services\Backups\PanelBackups;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * G05: the panel side of "cf-agent panel backup" on the panel server, for example before an
 * update of the panel. "config" gives the backup storage of the panel backups as JSON.
 * "record" records a backup that the agent made.
 */
#[Signature('cloudfactory:panel-backup {action : config or record} {--kind=manual} {--snapshot=} {--size=0} {--forgotten=*}')]
#[Description('Give the backup storage of the panel backups, or record a panel backup')]
class PanelBackup extends Command
{
    public function handle(): int
    {
        return match ($this->argument('action')) {
            'config' => $this->config(),
            'record' => $this->record(),
            default => $this->failWith('The action is "config" or "record".'),
        };
    }

    private function config(): int
    {
        // The output has the shared key of the backup storage. Only root on the panel server
        // runs this command, in the container of the panel.
        $this->line((string) json_encode(BackupController::hasTarget() ? [
            'target' => BackupController::panelRepository(),
            'credentials' => (object) BackupController::credentials(),
            'retention' => PanelBackups::retention('manual'),
        ] : ['target' => null], JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    private function record(): int
    {
        $kind = (string) $this->option('kind');
        if (! in_array($kind, ['manual', 'update'], true)) {
            return $this->failWith('The kind is "manual" or "update".');
        }
        if (! PanelBackups::record($kind, (string) $this->option('snapshot'), (int) $this->option('size'), (array) $this->option('forgotten'), BackupController::panelRepository())) {
            return $this->failWith('The snapshot ID is not valid.');
        }
        $this->line('Recorded the panel backup.');

        return self::SUCCESS;
    }

    private function failWith(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
