<?php

namespace App\Console\Commands;

use App\Services\DatabaseDumps;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Removes the files of the database dumps that expired, and marks the dumps as expired. An
 * export that is not complete after one day fails.
 */
#[Signature('cloudfactory:expire-database-dumps')]
#[Description('Remove the files of the database dumps that expired')]
class ExpireDatabaseDumps extends Command
{
    public function handle(): int
    {
        $count = DatabaseDumps::expire();
        $this->info("Changed {$count} database ".($count === 1 ? 'dump' : 'dumps').'.');

        return self::SUCCESS;
    }
}
