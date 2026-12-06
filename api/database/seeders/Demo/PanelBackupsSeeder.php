<?php

namespace Database\Seeders\Demo;

use App\Http\Controllers\Api\BackupController;
use App\Models\PanelSnapshot;

/**
 * G05: the encrypted backups of the panel. One for each of the last seven nights, one manual
 * backup, and the backup before the last update of the panel.
 */
class PanelBackupsSeeder extends AreaSeeder
{
    private const MB = 1024 ** 2;

    public function run(): void
    {
        $target = BackupController::panelRepository();
        for ($night = 1; $night <= 7; $night++) {
            $this->snapshot('scheduled', today()->subDays($night - 1)->setTime(3, 1), (48 - $night) * self::MB, $target);
        }
        $this->snapshot('update', today()->subDays(4)->setTime(14, 20), 44 * self::MB, $target);
        $this->snapshot('manual', today()->subDays(2)->setTime(10, 5), 46 * self::MB, $target);
    }

    private function snapshot(string $kind, \DateTimeInterface $at, int $size, string $target): void
    {
        $snapshot = new PanelSnapshot(['kind' => $kind, 'restic_id' => hash('sha256', 'panel '.$kind.$at->format('c')), 'size_bytes' => $size, 'target' => $target]);
        $snapshot->created_at = $at > now() ? now()->subHours(20) : $at;
        $snapshot->save();
    }
}
