<?php

namespace Database\Seeders\Demo;

use App\Models\Setting;
use App\Services\PanelUpdates;
use App\Services\ReleaseChecker;
use Database\Seeders\DemoSeeder;

/**
 * G20: a new release of the panel is available, and the last update of the panel succeeded.
 * The release is newer than the release of the demonstration (DemoSeeder::AGENT). The demo
 * agent changes no panel, so the panel of the demonstration keeps its version.
 */
class PanelUpdateSeeder extends AreaSeeder
{
    public function run(): void
    {
        [$major, $minor, $patch] = ReleaseChecker::parse(DemoSeeder::AGENT);
        Setting::put(ReleaseChecker::SETTING, ['version' => $major.'.'.($minor + 1).'.0', 'checkedAt' => now()->subHours(5)->toIso8601String(), 'error' => null]);
        // The update of the backup "Before an update" (PanelBackupsSeeder).
        $startedAt = today()->subDays(4)->setTime(14, 18);
        Setting::put(PanelUpdates::SETTING, [
            'id' => '01KA0J6Q8M3F5Z7X9C2B4D6E8G',
            'fromVersion' => $major.'.'.$minor.'.'.max(0, $patch - 1),
            'toVersion' => DemoSeeder::AGENT,
            'state' => 'done',
            'stage' => 'panel',
            'jobId' => null,
            'skipBackup' => false,
            'agentReplaced' => true,
            'agentFinishedAt' => $startedAt->copy()->addMinutes(6)->toIso8601String(),
            'error' => null,
            'startedAt' => $startedAt->toIso8601String(),
            'finishedAt' => $startedAt->copy()->addMinutes(9)->toIso8601String(),
        ]);
    }
}
