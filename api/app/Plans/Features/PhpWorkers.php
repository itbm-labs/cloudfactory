<?php

namespace App\Plans\Features;

use App\Models\Plan;
use App\Models\Website;
use App\Plans\PlanFeatures;
use App\Plans\PlanLimit;
use App\Validation\InputRules;

/**
 * The largest number of PHP requests that a website runs at the same time: the PHP-FPM
 * processes of Apache, or the PHP threads of FrankenPHP. A website can set a smaller number
 * (RuntimeController). The agent gives the number to the container (docs/php.md#php-workers).
 */
class PhpWorkers extends PlanLimit
{
    public const DEFAULT = 10;

    public function key(): string
    {
        return 'php_workers';
    }

    public function label(): string
    {
        return 'PHP workers';
    }

    public function description(): string
    {
        return 'The largest number of PHP requests that a website runs at the same time. A website can set a smaller number.';
    }

    public function default(): int
    {
        return self::DEFAULT;
    }

    public function max(): int
    {
        return InputRules::MAX_PHP_WORKERS;
    }

    public function rules(): array
    {
        return ['integer', 'min:1', 'max:'.$this->max()];
    }

    /**
     * The PHP worker limit of a plan. A test can replace the features (PlanFeatures::use), so
     * the limit does not need the class in the list of the features.
     */
    public static function limitOf(?Plan $plan): int
    {
        return (int) (PlanFeatures::values($plan?->features)['php_workers'] ?? self::DEFAULT);
    }

    /**
     * The number of PHP workers that the agent gives to the container of a website: the number
     * of the website, but not more than the limit of its plan. $limit replaces the limit of the
     * plan, for example the limit before a change of the plan. 0 for a website that is not PHP,
     * and for a background worker, which answers no requests.
     */
    public static function of(Website $website, ?int $limit = null): int
    {
        if (! $website->image?->isPhp() || $website->isWorker()) {
            return 0;
        }
        $limit ??= self::limitOf($website->plan);

        return min($website->php_workers ?? $limit, $limit);
    }
}
