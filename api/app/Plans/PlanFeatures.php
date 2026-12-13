<?php

namespace App\Plans;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\User;
use App\Models\Website;
use Illuminate\Validation\ValidationException;

/**
 * The switches and limits of the plans: one class for each feature in app/Plans/Features,
 * sorted by key.
 */
final class PlanFeatures
{
    /** @var array<string, PlanFeature>|null */
    private static ?array $features = null;

    /** @return array<string, PlanFeature> */
    public static function all(): array
    {
        if (self::$features === null) {
            $classes = array_map(fn (string $file) => __NAMESPACE__.'\\Features\\'.basename($file, '.php'), glob(__DIR__.'/Features/*.php') ?: []);
            self::$features = self::byKey(array_map(fn (string $class) => new $class, $classes));
        }

        return self::$features;
    }

    /**
     * Replaces the features, for a test. Call it with null to find the classes again.
     *
     * @param  list<PlanFeature>|null  $features
     */
    public static function use(?array $features): void
    {
        self::$features = $features === null ? null : self::byKey($features);
    }

    public static function get(string $key): PlanFeature
    {
        return self::all()[$key] ?? throw new \LogicException("The plan feature \"{$key}\" does not exist.");
    }

    /** The validation rules of the "features" object of a request for a plan. */
    public static function rules(): array
    {
        // A request can give only the features that exist.
        $keys = array_keys(self::all());
        $rules = ['features' => ['sometimes', ...($keys ? ['array:'.implode(',', $keys)] : ['array', 'size:0'])]];
        foreach (self::all() as $key => $feature) {
            $rules["features.{$key}"] = $feature->rules();
        }

        return $rules;
    }

    /**
     * The values of the features in a valid request, merged with the values that the plan
     * has. A request can give only some features.
     *
     * @param  array<string, mixed>  $given
     * @param  array<string, mixed>  $current
     * @return array<string, bool|int>
     */
    public static function merge(array $given, array $current): array
    {
        $values = array_intersect_key($current, self::all());
        foreach ($given as $key => $value) {
            $values[$key] = self::get($key)->cast($value);
        }
        ksort($values);

        return $values;
    }

    /**
     * The value of each feature for a plan: the value of the plan, or the default.
     *
     * @param  array<string, mixed>|null  $stored
     * @return array<string, bool|int>
     */
    public static function values(?array $stored): array
    {
        $values = [];
        foreach (self::all() as $key => $feature) {
            $values[$key] = array_key_exists($key, $stored ?? []) ? $feature->cast($stored[$key]) : $feature->default();
        }

        return $values;
    }

    /**
     * The plans that must allow a switch of a website or of a customer: the plan of the website
     * (or of the customer), then the plan of each reseller above the customer, nearest first. A
     * reseller cannot give a feature that its own plan does not have. $plan replaces the first
     * plan, for a new website of the customer with that plan.
     *
     * @return list<Plan>
     */
    public static function plansOf(Website|Customer $subject, ?Plan $plan = null): array
    {
        $customer = $subject instanceof Website ? $subject->customer : $subject;
        $plans = [$plan ?? $subject->plan];
        if ($customer?->reseller_id !== null) {
            foreach ($customer->ancestors()->load('plan') as $reseller) {
                $plans[] = $reseller->plan;
            }
        }

        return array_values(array_filter($plans));
    }

    /** True when each plan of the website or of the customer allows the switch (plansOf). */
    public static function allows(Website|Customer $subject, string $key, ?Plan $plan = null): bool
    {
        self::get($key);
        foreach (self::plansOf($subject, $plan) as $each) {
            if (! $each->allows($key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Refuses a request when a plan of the website or of the customer does not allow the switch
     * (plansOf). The switches of a website use the plan of the website. The switches of a
     * customer, for example "email", use the plan of the customer. The message names only the
     * resellers that the reader knows (ProviderNames).
     *
     * @throws ValidationException
     */
    public static function requireFor(Website|Customer $subject, string $key, ?Plan $plan = null): void
    {
        $feature = self::get($key);
        $noun = $feature instanceof PlanSwitch ? $feature->noun() : $feature->label();
        $customer = $subject instanceof Website ? $subject->customer : $subject;
        $first = $plan ?? $subject->plan;
        if ($first !== null && ! $first->allows($key)) {
            throw ValidationException::withMessages(['plan' => "The {$first->name} plan does not include {$noun}. ".($customer ? ProviderNames::askForPlan($customer) : 'Ask your provider for a different plan.')]);
        }
        if ($customer?->reseller_id === null) {
            return;
        }
        // The plan of each reseller above the customer, nearest first (plansOf).
        foreach ($customer->ancestors()->load('plan') as $reseller) {
            if ($reseller->plan === null || $reseller->plan->allows($key)) {
                continue;
            }
            throw ValidationException::withMessages(['plan' => match (true) {
                ProviderNames::isOwn($customer, $reseller) => "Your {$reseller->plan->name} plan does not include {$noun}. Ask your provider for a different plan.",
                ProviderNames::knows($customer, $reseller) => "The plan of {$reseller->name} does not include {$noun}.",
                default => ProviderNames::provider($customer)." cannot give {$noun} now.",
            }]);
        }
    }

    /**
     * Refuses a request of an owner when a plan of the website or of the customer does not allow
     * the switch, for example "self_restore". Administrators and resellers are not limited.
     *
     * @throws ValidationException
     */
    public static function requireForOwner(?User $user, Website|Customer $subject, string $key): void
    {
        if ($user === null || $user->role === Role::Owner) {
            self::requireFor($subject, $key);
        }
    }

    /** Refuses a request when the switch of the plan is off. */
    public static function require(?Plan $plan, string $key, string $message): void
    {
        if ($plan === null || ! $plan->allows($key)) {
            throw ValidationException::withMessages(['plan' => $message]);
        }
    }

    /**
     * @param  list<PlanFeature>  $features
     * @return array<string, PlanFeature>
     */
    private static function byKey(array $features): array
    {
        $byKey = [];
        foreach ($features as $feature) {
            $byKey[$feature->key()] = $feature;
        }
        ksort($byKey);

        return $byKey;
    }
}
