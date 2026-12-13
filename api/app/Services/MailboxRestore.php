<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\MailBackupController;
use App\Models\AgentJob;
use App\Models\Customer;
use App\Models\DeletedMailbox;
use App\Models\Mailbox;
use App\Models\MailboxSnapshot;
use App\Models\MailDomain;
use App\Models\Server;
use App\Plans\PlanFeatures;
use Illuminate\Validation\ValidationException;

/**
 * G15: the removal of a mailbox with a last backup, and the restore of a deleted mailbox
 * (docs/installation.md#restore-a-deleted-mailbox).
 *
 * - Before the mail server removes a mailbox, it makes a last backup of the mailbox. A backup
 *   that fails does not stop the removal.
 * - The panel keeps the record of the mailbox while its backups stay.
 * - A restore makes the mailbox again with the same ID, the same size and encryption, and a
 *   new password. When the mail server has the mailbox, the restore of its newest backup
 *   starts.
 */
final class MailboxRestore
{
    /** The payload value of the last backup before the removal. */
    public const THEN_REMOVE = 'thenRemoveMailbox';

    /** The payload value of a new mailbox: the ID of the backup to restore into it. */
    public const THEN_RESTORE = 'thenRestoreBackup';

    public function __construct(private JobDispatcher $jobs) {}

    /**
     * Starts the last backup before the removal of a mailbox, or gives null when the mailbox
     * has no backups.
     *
     * @param  array<string, mixed>  $remove  the payload of the removal
     */
    public function lastBackup(Mailbox $mailbox, string $previousStatus, array $remove): ?AgentJob
    {
        if (! BackupController::hasTarget() || $previousStatus !== MailDomain::ACTIVE || ! in_array($mailbox->domain->server->state, Server::WORKING, true)) {
            return null;
        }

        // The removal waits in the payload of the backup.
        return MailBackupController::start($this->jobs, $mailbox, 'manual', "Last backup of mailbox {$mailbox->address()} before the removal", [self::THEN_REMOVE => $remove]);
    }

    /** Keeps the record of a mailbox that the mail server removed (JobOutcome). */
    public static function recordDeleted(Mailbox $mailbox): void
    {
        $days = max(0, (int) config('cloudfactory.deleted_mailbox_backup_days', 30));
        if ($days === 0 || ! MailboxSnapshot::where('mailbox_id', $mailbox->id)->exists()) {
            return;
        }
        DeletedMailbox::updateOrCreate(['id' => $mailbox->id], [
            'customer_id' => $mailbox->customer_id,
            'mail_domain_id' => $mailbox->mail_domain_id,
            'local_part' => $mailbox->local_part,
            'address' => $mailbox->address(),
            'record' => [
                'quotaBytes' => $mailbox->quota_bytes,
                'encryption' => $mailbox->encryption,
                'publicKey' => $mailbox->public_key,
                'privateKey' => $mailbox->private_key,
            ],
            'deleted_at' => now(),
            'remove_after' => now()->addDays($days),
        ]);
    }

    /**
     * The weekly prune removed the backups of deleted mailboxes from the repository of a
     * server. A record is gone when no backup of its mailbox stays.
     *
     * @param  list<string>  $mailboxIds
     */
    public static function backupsGone(array $mailboxIds): void
    {
        foreach ($mailboxIds as $id) {
            if (! MailboxSnapshot::where('mailbox_id', $id)->exists()) {
                DeletedMailbox::whereKey($id)->delete();
            }
        }
    }

    /**
     * Makes a deleted mailbox again, with a new password. The restore of its newest backup
     * starts when the mail server has the mailbox.
     *
     * @return array{mailbox: Mailbox, password: string, job: AgentJob}
     *
     * @throws ValidationException
     */
    public function start(DeletedMailbox $deleted): array
    {
        if ($deleted->remove_after->isPast()) {
            throw ValidationException::withMessages(['mailbox' => 'The panel removes the backups of this mailbox now. It cannot restore the mailbox.']);
        }
        $domain = MailDomain::with(['server', 'customer.plan'])->findOrFail($deleted->mail_domain_id);
        $customer = $domain->customer;
        abort_if($customer->isSuspended(), 409, 'This customer is suspended. Lift the suspension before you restore a mailbox.');
        PlanFeatures::requireFor($customer, 'email');
        BackupController::requireTarget();
        Mail::refuseRemoved($domain, 'mailbox', 'mail domain');
        $snapshot = $this->newestBackup($deleted, $domain);
        $record = $deleted->record;
        $quota = (int) ($record['quotaBytes'] ?? Mailbox::MIN_QUOTA);
        $mailbox = Mail::locked($customer, function (Customer $customer) use ($deleted, $domain, $record, $quota) {
            // A transfer of a website gives the mail domain to a different customer, and removes
            // its deleted mailboxes (WebsiteTransfer). The lock on the customer waits for it.
            if (MailDomain::whereKey($domain->id)->value('customer_id') !== $deleted->customer_id) {
                throw ValidationException::withMessages(['mailbox' => 'The mail domain of this mailbox went to a different customer. The mailbox cannot come back.']);
            }
            if (! Mail::addressFree($domain, $deleted->local_part)) {
                throw ValidationException::withMessages(['mailbox' => "The address {$deleted->address} is in use now. Remove the mailbox or the alias with this address first."]);
            }
            Mail::checkPlan($customer, $quota);
            $mailbox = new Mailbox([
                'customer_id' => $customer->id, 'mail_domain_id' => $domain->id, 'local_part' => $deleted->local_part, 'quota_bytes' => $quota,
                'status' => MailDomain::PENDING, 'private_key' => $record['privateKey'] ?? null,
                // The private key keeps the password from before the removal.
                'key_password_current' => false,
            ]);
            $mailbox->id = $deleted->id;
            $mailbox->save();
            // The weekly prune keeps the backups of the mailbox now.
            MailboxSnapshot::where('mailbox_id', $mailbox->id)->update(['remove_after' => null]);
            $deleted->delete();

            return $mailbox->setRelation('domain', $domain);
        });
        $password = Mail::password();
        $key = is_string($record['publicKey'] ?? null) && $record['publicKey'] !== '' ? $record['publicKey'] : null;
        $job = $this->jobs->dispatch($domain->server, AgentAction::SetMailbox, [
            'mailboxId' => $mailbox->id, 'domain' => $domain->name, 'localPart' => $mailbox->local_part, 'quotaBytes' => $quota,
            'passwordHash' => Mail::hash($password), 'create' => true,
            ...($key ? ['setEncryption' => true, 'publicKey' => $key] : []),
            self::THEN_RESTORE => $snapshot->id,
        ], "Restore deleted mailbox {$mailbox->address()}", customerId: $customer->id);

        return ['mailbox' => $mailbox, 'password' => $password, 'job' => $job];
    }

    /**
     * A job of a mailbox ended (JobOutcome). The removal follows the last backup, and the
     * restore of the backup follows a mailbox that the mail server made again.
     */
    public static function jobFinished(AgentJob $job, bool $succeeded): void
    {
        $p = $job->payload;
        if ($job->action === AgentAction::BackupMailbox && is_array($p[self::THEN_REMOVE] ?? null)) {
            $mailbox = Mailbox::with('domain.server')->find($p['mailboxId'] ?? '');
            if ($mailbox && $mailbox->status === MailDomain::REMOVING) {
                app(JobDispatcher::class)->dispatch($mailbox->domain->server, AgentAction::DeleteMailbox, $p[self::THEN_REMOVE], "Remove mailbox {$mailbox->address()}", customerId: $mailbox->customer_id);
            }

            return;
        }
        if ($job->action !== AgentAction::SetMailbox || ! $succeeded || ! is_string($p[self::THEN_RESTORE] ?? null)) {
            return;
        }
        $mailbox = Mailbox::with('domain.server')->find($p['mailboxId'] ?? '');
        $snapshot = MailboxSnapshot::where('mailbox_id', $mailbox?->id)->find($p[self::THEN_RESTORE]);
        $server = $snapshot ? Server::find($snapshot->server_id) : null;
        if (! $mailbox || ! $server) {
            return;
        }
        app(JobDispatcher::class)->dispatch($server, AgentAction::RestoreMailbox, [
            'mailboxId' => $mailbox->id, 'domain' => $mailbox->domain->name, 'localPart' => $mailbox->local_part,
            'backupId' => $snapshot->id,
            'snapshotId' => $snapshot->restic_id,
            'target' => BackupController::repository($server),
        ], "Restore the messages of {$mailbox->address()}", customerId: $mailbox->customer_id);
    }

    /**
     * The newest backup of a deleted mailbox that the mail server of its domain can restore:
     * a backup in the repository of that server, or of a member of its mail cluster.
     *
     * @throws ValidationException
     */
    public function newestBackup(DeletedMailbox $deleted, MailDomain $domain): MailboxSnapshot
    {
        $home = $domain->server;
        $servers = $home->mail_cluster_id === null ? [$home->id] : Server::where('mail_cluster_id', $home->mail_cluster_id)->pluck('id')->all();
        $snapshot = MailboxSnapshot::where('mailbox_id', $deleted->id)->whereIn('server_id', $servers)->latest()->first();
        if (! $snapshot) {
            throw ValidationException::withMessages(['mailbox' => 'The mail server of this mail domain has no backup of this mailbox.']);
        }

        return $snapshot;
    }
}
