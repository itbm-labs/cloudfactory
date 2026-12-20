<?php

namespace App\Console\Commands;

use App\Services\ImageScans;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * The scheduled vulnerability scans of the images (App\Services\ImageScans). The scheduler runs
 * this command each 10 minutes. It starts the scans that are due, and removes the scans of the
 * versions that no website runs. The scans of the websites of a suspended customer wait until
 * the suspension ends.
 */
#[Signature('cloudfactory:image-scans')]
#[Description('Start the vulnerability scans of the images that are due')]
class RunImageScans extends Command
{
    public function handle(ImageScans $scans): int
    {
        $now = Carbon::now('UTC');
        $removed = ImageScans::prune($now);
        if (! ImageScans::enabled()) {
            $this->line('The image scans are off.');

            return self::SUCCESS;
        }
        $count = $scans->scheduled($now);
        $this->line("Started {$count} image scans. Removed {$removed} old scans.");

        return self::SUCCESS;
    }
}
