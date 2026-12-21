<?php

namespace App\Plans\Features;

use App\Models\Customer;
use App\Plans\PlanLimit;

/**
 * The number of emails that all the mailboxes of one mail domain of the customer can send
 * together in one UTC hour. Each recipient counts as one email. 0 is no limit
 * (App\Services\MailLimits).
 */
class MailDomainSendsPerHour extends PlanLimit
{
    public const KEY = 'mail_domain_sends_per_hour';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Emails each hour from a mail domain';
    }

    public function description(): string
    {
        return 'Each recipient counts as one email. 0: no limit.';
    }

    public function default(): int
    {
        return 0;
    }

    public function zeroIsNoLimit(): bool
    {
        return true;
    }
}
