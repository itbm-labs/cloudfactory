<?php

namespace Database\Seeders\Demo;

/**
 * G18: the plans Business and Agency have more than one backup of each website each day, and
 * one website leaves out its cache and its logs from the backups.
 */
class BackupScheduleSeeder extends AreaSeeder
{
    public function run(): void
    {
        foreach (['Business' => 2, 'Agency' => 4] as $name => $perDay) {
            $plan = $this->plan($name);
            $plan->features = [...($plan->features ?? []), 'backupsPerDay' => $perDay];
            $plan->saveQuietly();
        }
        $website = $this->website('acme.example.com');
        $website->backup_excludes = ['/public/wp-content/cache', '/storage/logs'];
        // The websites list shows the time of the last change of a website.
        $website->timestamps = false;
        $website->saveQuietly();
    }
}
