<?php

namespace App\Plans\Features;

use App\Models\Customer;
use App\Plans\PlanFeatures;
use App\Plans\PlanLimit;
use App\Services\MailLimits;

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

    /**
     * The limit of the customer: the smallest limit of its plan and of the plans of the resellers
     * above it, or 0. A test can replace the features (PlanFeatures::use), so the limit does not
     * need the class in the list of the features.
     */
    public static function limitOf(?Customer $customer): int
    {
        return $customer === null ? 0 : MailLimits::smallest(PlanFeatures::plansOf($customer), self::KEY);
    }
}
