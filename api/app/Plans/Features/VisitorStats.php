<?php

namespace App\Plans\Features;

use App\Plans\PlanSwitch;

/** The users can turn on the visitor statistics of a website (docs/visitor-statistics.md). */
class VisitorStats extends PlanSwitch
{
    public function key(): string
    {
        return 'visitor_stats';
    }

    public function label(): string
    {
        return 'Visitor statistics';
    }

    public function noun(): string
    {
        return 'visitor statistics';
    }

    public function description(): string
    {
        return 'The users can turn on the visitor statistics of a website: page views, visitors, pages, referrers and countries.';
    }

    public function default(): bool
    {
        return true;
    }
}
