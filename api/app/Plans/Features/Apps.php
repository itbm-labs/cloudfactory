<?php

namespace App\Plans\Features;

use App\Plans\PlanLimit;

/**
 * The number of websites of a customer with an app from an app pack (docs/packs.md). The panel
 * checks the limit when it makes the website. When the customer has a reseller, the websites
 * with an app of all the customers of the reseller also count against the plan of the
 * reseller.
 */
final class Apps extends PlanLimit
{
    public function key(): string
    {
        return 'apps';
    }

    public function label(): string
    {
        return 'Websites with an app';
    }

    public function description(): string
    {
        return 'The number of websites of a customer with an app from an app pack, for example Joomla. WordPress does not count. 0: the customer cannot install an app.';
    }

    public function default(): int
    {
        return 0;
    }

    public function max(): int
    {
        return 1000;
    }
}
