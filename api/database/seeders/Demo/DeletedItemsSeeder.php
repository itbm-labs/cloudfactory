<?php

namespace Database\Seeders\Demo;

use App\Enums\DomainKind;
use App\Models\BackupRemoval;
use App\Models\CronJob;
use App\Models\DatabaseServer;
use App\Models\DeletedMailbox;
use App\Models\DeletedWebsite;
use App\Models\Mailbox;
use App\Models\MailboxSnapshot;
use App\Models\MailDomain;
use App\Models\Snapshot;
use App\Models\Website;
use App\Services\MailboxRestore;
use App\Services\WebsiteRebuild;

/**
 * G15: Acme Ltd removed its blog two days ago and the mailbox press@ five days ago. Their
 * backups stay, so the Websites page and the Email page show them under "Recently deleted".
 */
class DeletedItemsSeeder extends AreaSeeder
{
    private const MB = 1024 ** 2;

    public function run(): void
    {
        $this->deletedWebsite();
        $this->deletedMailbox();
    }

    private function deletedWebsite(): void
    {
        $acme = $this->customer('it@acme.example.com');
        $server = $this->server('web-1');
        $name = 'blog.acme.example.com';
        $unixUser = 'blogacme_'.substr(hash('sha256', $name), 0, 4);
        $website = new Website([
            'name' => $name, 'application' => 'WordPress', 'customer_id' => $acme->id, 'server_id' => $server->id, 'plan_id' => $acme->plan_id,
            'image_id' => $this->website('acme.example.com')->image_id, 'unix_user' => $unixUser, 'status' => 'running',
            'extensions' => ['opcache', 'intl', 'gd', 'zip'], 'php_ini' => ['memory_limit' => '256M'], 'limits' => $acme->plan->limits, 'document_root' => '.',
        ]);
        $website->created_at = now()->subDays(300);
        // The tunnels of the servers do not change: the website is gone again below.
        Website::withoutEvents(fn () => $website->save());
        $website->domains()->create(['name' => $name, 'kind' => DomainKind::Primary, 'verification_token' => 'cf-demo', 'verified_at' => now(), 'dns_points_here' => true,
            'certificate_state' => 'valid', 'certificate_expires_at' => now()->addDays(40)]);
        $databaseServer = DatabaseServer::where(['customer_id' => $acme->id, 'server_id' => $server->id, 'engine' => 'mariadb'])->orderBy('port')->firstOrFail();
        $database = $website->databases()->create(['engine' => 'mariadb', 'name' => "{$unixUser}_wp", 'size_bytes' => 120 * self::MB, 'database_server_id' => $databaseServer->id]);
        $user = $website->databaseUsers()->create(['engine' => 'mariadb', 'name' => "{$unixUser}_wp", 'access' => 'website', 'database_server_id' => $databaseServer->id]);
        $user->databases()->attach($database->id, ['privileges' => 'readwrite']);
        CronJob::create(['website_id' => $website->id, 'schedule' => '*/15 * * * *', 'command' => 'wp cron event run --due-now', 'enabled' => true]);

        // Three nights of backups, and the last backup before the removal. It has the
        // password hash of the database user.
        $deletedAt = now()->subDays(2)->setTime(16, 12);
        $key = "mariadb:{$unixUser}_wp";
        foreach ([3, 2, 1] as $night) {
            $this->snapshot($website, 'scheduled', $deletedAt->copy()->subDays($night)->setTime(3, 4), $key);
        }
        $this->snapshot($website, 'manual', $deletedAt->copy()->subMinutes(2), $key, [$key => '*'.strtoupper(sha1($key))]);

        WebsiteRebuild::recordDeleted($website);
        BackupRemoval::create(['website_id' => $website->id, 'server_id' => $server->id, 'website_name' => $name, 'remove_after' => $deletedAt->copy()->addDays(30), 'files_only' => false]);
        Website::withoutEvents(fn () => $website->delete());
        DeletedWebsite::whereKey($website->id)->update(['deleted_at' => $deletedAt, 'remove_after' => $deletedAt->copy()->addDays(30)]);
    }

    private function deletedMailbox(): void
    {
        $domain = MailDomain::where('name', 'acme.example.com')->firstOrFail();
        $mailbox = Mailbox::create(['customer_id' => $domain->customer_id, 'mail_domain_id' => $domain->id, 'local_part' => 'press', 'quota_bytes' => 1024 * self::MB,
            'used_bytes' => 180 * self::MB, 'status' => MailDomain::ACTIVE]);
        $deletedAt = now()->subDays(5)->setTime(11, 30);
        for ($night = 7; $night >= 0; $night--) {
            $at = $night === 0 ? $deletedAt->copy()->subMinute() : $deletedAt->copy()->subDays($night)->setTime(2, 10);
            $size = (int) ($mailbox->used_bytes * (1 - $night * 0.01));
            $snapshot = new MailboxSnapshot(['mailbox_id' => $mailbox->id, 'address' => $mailbox->address(), 'server_id' => $domain->server_id, 'kind' => $night === 0 ? 'manual' : 'scheduled',
                'restic_id' => hash('sha256', $mailbox->id.$at->format('c')), 'size_bytes' => $size, 'messages' => intdiv($size, 80 * 1024)]);
            $snapshot->created_at = $at;
            $snapshot->save();
        }
        MailboxRestore::recordDeleted($mailbox);
        $mailbox->delete();
        MailboxSnapshot::where('mailbox_id', $mailbox->id)->update(['remove_after' => $deletedAt->copy()->addDays(30)]);
        DeletedMailbox::whereKey($mailbox->id)->update(['deleted_at' => $deletedAt, 'remove_after' => $deletedAt->copy()->addDays(30)]);
    }

    /** @param  array<string, string>|null  $hashes */
    private function snapshot(Website $website, string $kind, \DateTimeInterface $at, string $database, ?array $hashes = null): void
    {
        $snapshot = new Snapshot([
            'website_id' => $website->id, 'kind' => $kind, 'restic_id' => hash('sha256', $website->id.$kind.$at->format('c')), 'size_bytes' => 830 * self::MB,
            'databases' => [$database], 'dump_hashes' => [$database => hash('sha256', $database.$at->format('c'))],
            'server_id' => $website->server_id, 'part' => Snapshot::WEBSITE, 'user_hashes' => $hashes,
        ]);
        $snapshot->created_at = $at;
        $snapshot->save();
    }
}
