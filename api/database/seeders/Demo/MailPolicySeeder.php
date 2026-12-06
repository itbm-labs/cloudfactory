<?php

namespace Database\Seeders\Demo;

use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\MailSenderRule;

/**
 * The policy of the mail domain acme.example.com: the mailbox info@ gets the mail for each
 * address that does not exist, and three sender rules.
 */
class MailPolicySeeder extends AreaSeeder
{
    public function run(): void
    {
        $domain = MailDomain::where('name', 'acme.example.com')->firstOrFail();
        $info = Mailbox::where('mail_domain_id', $domain->id)->where('local_part', 'info')->where('status', MailDomain::ACTIVE)->firstOrFail();
        $domain->update(['catch_all' => $info->local_part]);

        // mailbox (null: all addresses of the domain), sender, action, days ago
        $rules = [
            [null, '@spam.example', MailSenderRule::BLOCK, 40],
            [null, '@partner.example.net', MailSenderRule::ALLOW, 25],
            [$info, 'news@shop.example', MailSenderRule::BLOCK, 6],
        ];
        foreach ($rules as [$mailbox, $sender, $action, $days]) {
            $rule = MailSenderRule::create(['customer_id' => $domain->customer_id, 'mail_domain_id' => $domain->id, 'mailbox_id' => $mailbox?->id, 'sender' => $sender, 'action' => $action]);
            $rule->forceFill(['created_at' => now()->subDays($days), 'updated_at' => now()->subDays($days)])->save();
        }
    }
}
