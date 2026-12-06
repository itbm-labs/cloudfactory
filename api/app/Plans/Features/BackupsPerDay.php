<?php

namespace App\Plans\Features;

use App\Plans\PlanLimit;

/**
 * G18: the number of scheduled backups of each website of the plan each day. The first backup
 * is at the time of the backup policy, and the others at the same interval after it
 * (BackupController::backupTimes).
 */
class BackupsPerDay extends PlanLimit
{
    /** The numbers that divide a day into equal intervals of whole hours. */
    public const VALUES = [1, 2, 3, 4, 6, 8, 12, 24];

    public function key(): string
    {
        return 'backupsPerDay';
    }

    public function label(): string
    {
        return 'Backups each day';
    }

    public function description(): string
    {
        return 'The number of scheduled backups of each website each day: 1, 2, 3, 4, 6, 8, 12 or 24.';
    }

    public function default(): int
    {
        return 1;
    }

    public function max(): int
    {
        return 24;
    }

    public function rules(): array
    {
        return ['integer', 'in:'.implode(',', self::VALUES)];
    }
}
