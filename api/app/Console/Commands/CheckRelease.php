<?php

namespace App\Console\Commands;

use App\Services\ReleaseChecker;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** G20: finds a new signed release for the panel. The scheduler runs it each day. */
#[Signature('cloudfactory:check-release')]
#[Description('Check the registry for a new signed release of the panel')]
class CheckRelease extends Command
{
    public function handle(): int
    {
        $result = ReleaseChecker::make()->check();
        if ($result['error'] !== null) {
            $this->error("The check failed: {$result['error']}");

            return self::FAILURE;
        }
        $this->line($result['version'] === null
            ? 'The panel has the newest release ('.ReleaseChecker::current().').'
            : "Release {$result['version']} is available. The panel has ".ReleaseChecker::current().'.');

        return self::SUCCESS;
    }
}
