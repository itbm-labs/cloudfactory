<?php

namespace App\Console\Commands;

use App\Enums\AgentAction;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\MailBackupController;
use App\Models\BackupRemoval;
use App\Models\Mailbox;
use App\Models\MailboxSnapshot;
use App\Models\MailDomain;
use App\Models\Server;
use App\Models\Setting;
use App\Models\Website;
use App\Services\Backups\BackupSchedule;
use App\Services\Backups\PanelBackups;
use App\Services\JobDispatcher;
use App\Services\PanelUpdates;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * FR-901 and FR-902: the nightly backup of each website and each mailbox at the time of the
 * backup policy (UTC), with the retention policy. On Sunday, each server also removes from its
 * repository the backups of the websites and the mailboxes that were deleted some time ago, the
 * backups of the files of the websites that moved to a different server some time ago, and the
 * data that no snapshot uses.
 * The scheduler runs this command each minute. It starts the backups once each day.
 *
 * G18: a plan can have more than one backup of each website each day (BackupSchedule).
 */
#[Signature('cloudfactory:backups {--now : Start the backups now}')]
#[Description('Start the scheduled backups of all websites and mailboxes')]
class RunBackups extends Command
{
    /** The maximum number of deleted websites, and of deleted mailboxes, in the weekly job of one server. */
    public const DELETED_WEBSITES = 200;

    public function handle(JobDispatcher $jobs): int
    {
        $policy = BackupController::policy();
        if (! BackupController::hasTarget()) {
            $this->line('No backup target is set.');

            return self::SUCCESS;
        }
        $now = Carbon::now('UTC');
        $today = $now->toDateString();
        if ($this->option('now') || ($now->format('H:i') >= $policy['time'] && Setting::get('backups_last_run') !== $today)) {
            Setting::put('backups_last_run', $today);
            $this->nightly($jobs, $now);
        }

        // G18: the backups after the first backup of the day, for the plans with more than
        // one backup each day. It starts after the nightly backups, and skips a website with
        // a backup in progress.
        if ($started = BackupSchedule::startDue($jobs, $now)) {
            $this->line("Started {$started} backups of the hour.");
        }

        return self::SUCCESS;
    }

    private function nightly(JobDispatcher $jobs, Carbon $now): void
    {
        $count = 0;
        // G18: a website with its backups off has only the backups that a user makes.
        Website::with('server')->whereNull('staging_of')->where('status', '!=', WebsiteStatus::Failed->value)->where('backups_enabled', true)->orderBy('name')
            ->each(function (Website $website) use ($jobs, &$count) {
                // The files of a website that moves are on the way to its new server.
                if ($website->status === WebsiteStatus::Moving) {
                    $this->line("No backup of {$website->name}: the website moves to a different server.");

                    return;
                }
                // A backup would start a database server that moves to a different server
                // (adversarial review, finding A4-01). The website has its backup the next night.
                if ($moving = BackupController::movingServerOf($website)) {
                    $this->line("No backup of {$website->name}: the database server {$moving->name} moves to a different server.");

                    return;
                }
                BackupController::start($jobs, $website, 'scheduled', "Nightly backup of {$website->name}");
                $count++;
            });
        $this->line("Started {$count} backups.");

        // The backup of each mailbox, on the server of its mail domain.
        $mailboxes = 0;
        $busy = MailBackupController::busyIds();
        Mailbox::with('domain.server')->where('status', MailDomain::ACTIVE)->orderBy('id')
            ->each(function (Mailbox $mailbox) use ($jobs, $busy, &$mailboxes) {
                // A backup that did not end yesterday continues. The mailbox has its backup
                // the next night.
                if (isset($busy[$mailbox->id])) {
                    return;
                }
                MailBackupController::start($jobs, $mailbox, 'scheduled', "Nightly backup of mailbox {$mailbox->address()}");
                $mailboxes++;
            });
        $this->line("Started {$mailboxes} mailbox backups.");

        // G05: the encrypted backup of the panel, on the panel server.
        if ($reason = PanelBackups::unavailable()) {
            $this->line("No panel backup: {$reason}");
        } elseif (PanelUpdates::active()) {
            // G20: the update of the panel makes its own backup, and then stops the panel.
            $this->line('No panel backup: an update of the panel is in progress.');
        } elseif (! PanelBackups::busy()) {
            PanelBackups::start($jobs, 'scheduled', 'Nightly backup of the panel');
            $this->line('Started the panel backup.');
        }

        // Audit finding S2: each server has its own repository, and removes its unused data
        // each week. A server that is not healthy does it in a later week.
        if ($now->isSunday()) {
            foreach (BackupController::repositoryServers()->whereIn('state', Server::WORKING)->orderBy('name')->get() as $server) {
                // Audit finding R8: the job also removes the backups of the websites and the
                // mailboxes that were deleted some time ago. A limit keeps the job short. The
                // rest goes next week. A website that moved to a different server: the job
                // removes only the backups of its files. The backups of its databases on this
                // server stay.
                $removals = BackupRemoval::where('server_id', $server->id)->where('remove_after', '<=', $now)->orderBy('remove_after')->limit(self::DELETED_WEBSITES)->get(['website_id', 'files_only']);
                $mailboxIds = MailboxSnapshot::where('server_id', $server->id)->where('remove_after', '<=', $now)->distinct()->orderBy('mailbox_id')->limit(self::DELETED_WEBSITES)->pluck('mailbox_id')->all();
                $jobs->dispatch($server, AgentAction::PruneBackups, [
                    'target' => BackupController::repository($server),
                    'forgetWebsiteIds' => $removals->where('files_only', false)->pluck('website_id')->values()->all(),
                    'forgetMovedWebsiteIds' => $removals->where('files_only', true)->pluck('website_id')->values()->all(),
                    'forgetMailboxIds' => $mailboxIds,
                ], "Remove unused backup data of {$server->name}");
                $this->line("Started the weekly prune on {$server->name}.");
            }
        }
    }
}
