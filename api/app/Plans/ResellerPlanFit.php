<?php

namespace App\Plans;

use App\Models\Customer;
use App\Models\Plan;
use Illuminate\Validation\ValidationException;

/**
 * A plan that a reseller makes must fit in the plan of the reseller (docs/plans.md). Each count
 * of a customer, each limit of a website and of a database server, each PHP extension and each
 * feature must not be more than the plan of the reseller gives. The check uses the values that
 * the plan gets, also the stored values and the defaults of the fields that a request omits.
 */
final class ResellerPlanFit
{
    /** The counts of a customer: the field of the request, the column, and the words. */
    private const COUNTS = [
        ['websites', 'websites', 'website', 'websites'],
        ['databaseServers', 'database_servers', 'database server', 'database servers'],
        ['databases', 'databases', 'database in each database server', 'databases in each database server'],
        ['mailboxes', 'mailboxes', 'mailbox', 'mailboxes'],
        ['dnsZones', 'dns_zones', 'DNS zone', 'DNS zones'],
        ['networks', 'networks', 'named network', 'named networks'],
    ];

    /**
     * The limits of each website that cannot be more than the limit of the reseller: the key and
     * the words after the value.
     */
    private const WEBSITE_LIMITS = [
        'vcpus' => 'vCPU for each website',
        'memoryBytes' => 'of memory for each website',
        'diskBytes' => 'of disk space for each website',
        'diskIoBytesPerSecond' => 'of disk I/O each second for each website',
        'processes' => 'processes for each website',
    ];

    /**
     * The limits of each website where 0 has a special meaning: the key, the words after the
     * value, and the meaning of 0. When the reseller has a limit, the plan must have a limit too.
     */
    private const ZERO_LIMITS = [
        'diskIops' => ['disk operations each second (IOPS) for each website', '0 is no limit'],
        'inodes' => ['files for each website', '0 is the limit from the disk space'],
        'bandwidthBytes' => ['of traffic each month for each website', '0 is no limit'],
    ];

    private const DATABASE_LIMITS = [
        'vcpus' => 'vCPU for each database server',
        'memoryBytes' => 'of memory for each database server',
        'diskBytes' => 'of disk space for each database server',
    ];

    /**
     * Refuses a plan of a reseller that does not fit in the plan of the reseller. Also refuses a
     * change of a plan that a reseller has, when a plan that the reseller made does not fit in it
     * any more. The errors are on the fields of the request.
     *
     * @param  Plan  $plan  The plan with its new values. The check does not save it.
     * @param  bool  $byAdministrator  The message names "the plan of the reseller", not "your plan".
     *
     * @throws ValidationException
     */
    public static function check(Plan $plan, bool $byAdministrator = false): void
    {
        $parent = $plan->reseller_id === null ? null : Customer::with('plan')->find($plan->reseller_id)?->plan;
        $errors = $parent === null ? [] : self::errors($plan, $parent, $byAdministrator ? 'The plan of the reseller' : 'Your plan');
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if ($plan->exists) {
            self::checkMadePlans($plan, Customer::where('plan_id', $plan->id)->where('role', 'reseller')->pluck('id')->all());
        }
    }

    /**
     * Refuses a new plan for a reseller when a plan that the reseller made does not fit in it.
     * The error is on $field.
     *
     * @throws ValidationException
     */
    public static function checkNewPlanOf(Customer $reseller, Plan $plan, string $field): void
    {
        self::checkMadePlans($plan, [$reseller->id], $field);
    }

    /**
     * Refuses a plan when a plan that one of the resellers made does not fit in it.
     *
     * @param  list<string>  $resellerIds  The resellers that have the plan.
     * @param  string|null  $field  The field of the error, or null for each field that does not fit.
     *
     * @throws ValidationException
     */
    private static function checkMadePlans(Plan $plan, array $resellerIds, ?string $field = null): void
    {
        if ($resellerIds === []) {
            return;
        }
        foreach (Plan::with('reseller')->whereIn('reseller_id', $resellerIds)->orderBy('name')->get() as $made) {
            $errors = self::errors($made, $plan, '');
            if ($errors !== []) {
                // The actor is an administrator or a reseller above the maker, so it knows the maker.
                $maker = $made->reseller?->name;
                $message = "The {$made->name} plan of {$maker} does not fit in the {$plan->name} plan. {$maker} or an administrator must change the {$made->name} plan first.";
                throw ValidationException::withMessages($field === null ? array_map(fn () => $message, $errors) : [$field => $message]);
            }
        }
    }

    /**
     * The fields of the plan that do not fit in the parent plan, with a message for each one.
     *
     * @param  string  $whose  The start of each message, for example "Your plan".
     * @return array<string, string>
     */
    public static function errors(Plan $plan, Plan $parent, string $whose): array
    {
        $plan = (clone $plan)->fillDefaults();
        $parent = (clone $parent)->fillDefaults();
        $errors = [];

        foreach (self::COUNTS as [$field, $column, $one, $many]) {
            $allowed = (int) $parent->{$column};
            if ((int) $plan->{$column} > $allowed) {
                $errors[$field] = "{$whose} allows ".number_format($allowed).' '.($allowed === 1 ? $one : $many).'.';
            }
        }
        if ((int) $plan->mail_storage_bytes > (int) $parent->mail_storage_bytes) {
            $errors['mailStorageBytes'] = "{$whose} allows ".self::size((int) $parent->mail_storage_bytes).' of mail storage.';
        }

        $limits = $plan->limits ?? [];
        $parentLimits = $parent->limits ?? [];
        foreach (self::WEBSITE_LIMITS as $key => $words) {
            $allowed = $parentLimits[$key] ?? 0;
            if (($limits[$key] ?? 0) > $allowed) {
                $errors["limits.{$key}"] = "{$whose} allows ".self::value($key, $allowed)." {$words}.";
            }
        }
        foreach (self::ZERO_LIMITS as $key => [$words, $zero]) {
            $allowed = (int) ($parentLimits[$key] ?? 0);
            $value = (int) ($limits[$key] ?? 0);
            if ($allowed > 0 && ($value === 0 || $value > $allowed)) {
                $errors["limits.{$key}"] = "{$whose} allows ".self::value($key, $allowed)." {$words}.".($value === 0 ? " Enter a limit: {$zero}." : '');
            } elseif ($key === 'inodes' && $allowed === 0 && $value > self::inodesFromDisk($parentLimits)) {
                // The plan of the reseller has the limit from its disk space. A plan with 0 has
                // the limit from a disk space that is not larger, and fits.
                $errors['limits.inodes'] = "{$whose} allows ".number_format(self::inodesFromDisk($parentLimits))." {$words} (the limit from its disk space).";
            }
        }

        $database = $plan->database_limits ?? [];
        $parentDatabase = $parent->database_limits ?? [];
        foreach (self::DATABASE_LIMITS as $key => $words) {
            $allowed = $parentDatabase[$key] ?? 0;
            if (($database[$key] ?? 0) > $allowed) {
                $errors["databaseLimits.{$key}"] = "{$whose} allows ".self::value($key, $allowed)." {$words}.";
            }
        }

        $extensions = array_values(array_diff($plan->php_extensions ?? [], $parent->php_extensions ?? []));
        if ($extensions !== []) {
            $errors['phpExtensions'] = "{$whose} does not include the PHP ".(count($extensions) === 1 ? 'extension ' : 'extensions ').implode(', ', $extensions).'.';
        }

        foreach (PlanFeatures::all() as $key => $feature) {
            if ($feature instanceof PlanSwitch && $plan->allows($key) && ! $parent->allows($key)) {
                $errors["features.{$key}"] = "{$whose} does not include {$feature->noun()}.";
            } elseif ($feature instanceof PlanLimit && $feature->zeroIsNoLimit()) {
                $allowed = $parent->limit($key);
                $value = $plan->limit($key);
                if ($allowed > 0 && ($value === 0 || $value > $allowed)) {
                    $errors["features.{$key}"] = "{$whose} sets the limit \"{$feature->label()}\" to ".self::featureValue($feature, $allowed).'.'.($value === 0 ? ' Enter a limit: 0 is no limit.' : '');
                }
            } elseif ($feature instanceof PlanLimit && $plan->limit($key) > $parent->limit($key)) {
                $errors["features.{$key}"] = "{$whose} sets the limit \"{$feature->label()}\" to ".self::featureValue($feature, $parent->limit($key)).'.';
            }
        }

        return $errors;
    }

    /** A value of a limit of a website or of a database server, in words. */
    private static function value(string $key, int|float $value): string
    {
        return match ($key) {
            // No rounding: the message must give the exact limit, for example 0.125.
            'vcpus' => rtrim(rtrim(number_format((float) $value, 10, '.', ''), '0'), '.'),
            'memoryBytes', 'diskBytes', 'diskIoBytesPerSecond', 'bandwidthBytes' => self::size((int) $value),
            default => number_format((int) $value),
        };
    }

    /**
     * The file limit of a website with 0 files in its limits: one file for each 4 KiB of the disk
     * limit, and not less than 65536. The agent uses the same rule (host.InodeLimit).
     */
    private static function inodesFromDisk(array $limits): int
    {
        return max(intdiv((int) ($limits['diskBytes'] ?? 0), 4096), 65536);
    }

    private static function featureValue(PlanLimit $feature, int $value): string
    {
        return match ($feature->unit()) {
            'bytes' => self::size($value),
            'per-second' => number_format($value).' each second',
            default => number_format($value),
        };
    }

    /** A size in GB, or in MB below 1 GB. */
    private static function size(int $bytes): string
    {
        return $bytes >= 1024 ** 3
            ? rtrim(rtrim(number_format($bytes / 1024 ** 3, 1), '0'), '.').' GB'
            : (int) round($bytes / 1024 ** 2).' MB';
    }
}
