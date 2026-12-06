<?php

namespace Database\Seeders\Demo;

use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\MailSendCount;
use App\Models\UsageAlert;
use App\Services\MailLimits;
use App\Services\MailSettings;

/**
 * The sending limits of the outgoing mail. The Starter and the Business plans limit each mailbox
 * and each mail domain, and mail-1 limits all its mailboxes together. In the previous and the
 * current hour, sales@acme.example.com sent almost all of its limit, and acme.example.com sent
 * more than 80% of its limit. Both have an alert, as after a mail report. Only the domain alert
 * sent an email. mail-1 has the limits already.
 */
class MailLimitsSeeder extends AreaSeeder
{
    public function run(): void
    {
        // plan, emails each hour from a mailbox, emails each hour from a mail domain
        foreach ([['Starter', 100, 300], ['Business', 200, 500]] as [$name, $mailbox, $domain]) {
            $plan = $this->plan($name);
            $plan->update(['features' => [...($plan->features ?? []), 'mail_sends_per_hour' => $mailbox, 'mail_domain_sends_per_hour' => $domain]]);
        }
        $server = $this->server('mail-1');
        $server->update(['mail_settings' => [...MailSettings::of($server), 'sendsPerHour' => 2000]]);

        $hour = now()->utc()->startOfHour();
        // address, emails this hour, emails refused this hour, emails in the previous hour
        $counts = [
            ['sales@acme.example.com', 188, 0, 176],
            ['info@acme.example.com', 142, 0, 150],
            ['olu@acme.example.com', 71, 0, 70],
            ['finance@acme.example.com', 12, 0, 10],
            ['orders@cornerbakery.example.org', 18, 0, 25],
            ['ada.adams@northwind.example.com', 64, 0, 51],
            ['ben.bello@northwind.example.com', 9, 0, 14],
        ];
        foreach ($counts as [$address, $sent, $refused, $before]) {
            MailSendCount::create(['server_id' => $server->id, 'address' => $address, 'hour_at' => $hour, 'sent' => $sent, 'refused' => $refused]);
            MailSendCount::create(['server_id' => $server->id, 'address' => $address, 'hour_at' => $hour->copy()->subHour(), 'sent' => $before, 'refused' => 0]);
        }

        $domain = MailDomain::where('name', 'acme.example.com')->firstOrFail();
        $sales = Mailbox::where('mail_domain_id', $domain->id)->where('local_part', 'sales')->firstOrFail();
        $mailbox = MailLimits::forMailboxes([$sales->setRelation('domain', $domain)])[$sales->id];
        $total = MailLimits::forMailDomains([$domain])[$domain->id];
        foreach ([[UsageAlert::MAIL_DOMAIN, $domain->id, $total, 25], [UsageAlert::MAILBOX, $sales->id, $mailbox, 35]] as [$type, $id, $use, $minutes]) {
            $percent = round($use['sentThisHour'] / $use['limitPerHour'] * 100, 1);
            UsageAlert::create([
                'subject_type' => $type, 'subject_id' => $id, 'customer_id' => $domain->customer_id, 'server_id' => $server->id,
                'resource' => MailLimits::RESOURCE, 'level' => UsageAlert::WARNING, 'used' => $use['sentThisHour'], 'limit' => $use['limitPerHour'],
                'percent' => $percent, 'notified_level' => $type === UsageAlert::MAIL_DOMAIN ? UsageAlert::WARNING : null, 'opened_at' => now()->subMinutes($minutes),
            ]);
        }

        $server->update(['mail_limits_hash' => MailLimits::hash(MailLimits::desired($server))]);
    }
}
