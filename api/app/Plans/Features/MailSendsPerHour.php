<?php

namespace App\Plans\Features;

use App\Models\Customer;
use App\Plans\PlanLimit;

/**
 * The number of emails that each mailbox of the customer can send in one UTC hour. Each
 * recipient counts as one email. 0 is no limit (App\Services\MailLimits).
 */
class MailSendsPerHour extends PlanLimit
{
    public const KEY = 'mail_sends_per_hour';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Emails each hour from a mailbox';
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
