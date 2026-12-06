<?php

namespace App\Plans\Features;

use App\Plans\PlanSwitch;

/** The page cache of the edge proxy (App\Services\WebsiteCache). */
final class PageCache extends PlanSwitch
{
    public function key(): string
    {
        return 'page_cache';
    }

    public function label(): string
    {
        return 'Page cache';
    }

    public function noun(): string
    {
        return 'the page cache';
    }

    public function description(): string
    {
        return 'A website can keep its pages in the page cache of the edge proxy.';
    }

    public function default(): bool
    {
        return true;
    }
}
