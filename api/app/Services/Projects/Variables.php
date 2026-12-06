<?php

namespace App\Services\Projects;

use App\Models\Project;
use App\Models\ProjectEnvironment;
use App\Models\SecretRef;
use App\Models\Website;
use App\Services\Secrets\Secrets;
use App\Services\Secrets\SecretUnavailable;
use App\Services\Storage\StorageWebsites;
use App\Validation\InputRules;
use Illuminate\Validation\ValidationException;

/**
 * The environment variables of a website container (docs/projects.md). A website gets the
 * shared variables of its project, then the variables of its environment, then its own
 * variables. A later value replaces an earlier value with the same name. AgentClient adds the
 * result to each job with the website, so the jobs never keep the values.
 *
 * A variable can also be a reference to a secret manager (docs/secret-managers.md). Until the
 * panel sends a job, a reference is a marker in the list: SECRET, the ID of the reference, the
 * account, the path and the key. Thus a change of a reference is a change of the variables.
 * forAgent() replaces each marker with the value from the secret manager.
 */
class Variables
{
    /** The start of the marker of a reference. A value of a variable cannot have "\0". */
    public const SECRET = "\0secret\0";

    /**
     * The variables of a website, a project or an environment: its values and its references.
     * $values replaces the current values, for example to check a change before the panel keeps
     * it. A value replaces a reference with the same name.
     *
     * @param  array<string, string>|null  $values
     * @return array<string, string>
     */
    public static function of(Website|Project|ProjectEnvironment $owner, ?array $values = null): array
    {
        $layer = [];
        foreach (SecretRef::where(Secrets::ownerColumn($owner), $owner->getKey())->get(['id', 'name', 'secret_account_id', 'path', 'key']) as $ref) {
            $layer[$ref->name] = self::SECRET.implode("\0", [$ref->id, $ref->secret_account_id, $ref->path, $ref->key]);
        }
        $layer = array_merge($layer, $values ?? $owner->variables());
        ksort($layer);

        return $layer;
    }

    /** True when the value is the marker of a reference. */
    public static function isSecret(string $value): bool
    {
        return str_starts_with($value, self::SECRET);
    }

    /**
     * The variables with a value in the panel: the list with no references.
     *
     * @param  array<string, string>  $variables
     * @return array<string, string>
     */
    public static function plain(array $variables): array
    {
        return array_filter($variables, fn (string $value) => ! self::isSecret($value));
    }

    /**
     * The variables for the agent: the references get their values from the secret managers.
     * AgentClient gives the instance of Secrets of the send, with its time limit.
     *
     * @return array<string, string>
     *
     * @throws SecretUnavailable
     */
    public static function forAgent(Website $website, ?Secrets $secrets = null): array
    {
        $all = self::forWebsite($website);
        $ids = [];
        foreach ($all as $name => $value) {
            if (self::isSecret($value)) {
                $ids[$name] = explode("\0", substr($value, strlen(self::SECRET)), 2)[0];
            }
        }
        if ($ids === []) {
            return $all;
        }
        $refs = SecretRef::with('account')->whereIn('id', array_values($ids))->get()->keyBy('id');
        $byName = [];
        foreach ($ids as $name => $id) {
            $ref = $refs[$id] ?? throw new SecretUnavailable("The reference of the variable {$name} does not exist. Try again.");
            // An account of a different customer never gives a value to this website.
            if (! $ref->account || ! $ref->account->usableBy((string) $website->customer_id)) {
                throw new SecretUnavailable("The secret manager of the variable {$name} does not belong to the customer of {$website->name}.");
            }
            $byName[$name] = $ref;
        }

        $values = array_merge($all, ($secrets ?? app(Secrets::class))->resolve($byName));
        ksort($values);

        return $values;
    }

    /**
     * Merges the variables in this order: the project, the environment, the website.
     *
     * @param  array<string, string>  $project
     * @param  array<string, string>  $environment
     * @param  array<string, string>  $own
     * @return array<string, string>
     */
    public static function merge(array $project, array $environment, array $own): array
    {
        // The names of the variables start with a letter or "_", so they stay strings here.
        $all = array_merge($project, $environment, $own);
        ksort($all);

        return $all;
    }

    /**
     * The variables that the website gets from its project and its environment.
     *
     * @return array<string, string>
     */
    public static function inherited(Website $website): array
    {
        $environment = $website->projectEnvironment;
        if (! $environment) {
            return [];
        }

        return self::merge(self::of($environment->project), self::of($environment), []);
    }

    /**
     * All variables of the website container, with a marker for each reference.
     *
     * @return array<string, string>
     */
    public static function forWebsite(Website $website): array
    {
        $environment = $website->projectEnvironment;

        return self::merge($environment ? self::of($environment->project) : [], $environment ? self::of($environment) : [], self::of($website));
    }

    /**
     * The agent refuses a website with more than MAX_ENVIRONMENT_VARIABLES variables. The panel
     * checks the total after each change: of the website, of its environment and of its project.
     *
     * @param  array<string, string>  $merged
     *
     * @throws ValidationException
     */
    public static function checkCount(Website $website, array $merged, string $field = 'variables'): void
    {
        $max = InputRules::MAX_ENVIRONMENT_VARIABLES;
        // The S3 variables of the storage of the website replace the variables with their names.
        $storage = StorageWebsites::namesFor($website);
        $count = count(array_unique([...array_keys($merged), ...$storage]));
        if ($count > $max) {
            $with = $storage === [] ? 'the variables of its project' : 'the variables of its project and of its storage';
            throw ValidationException::withMessages([$field => "The website {$website->name} would have {$count} environment variables with {$with}. A website can have {$max}. Remove some variables first."]);
        }
    }

    /**
     * Applies a change of variables: sets each name with a value, and removes each name with
     * the value null.
     *
     * @param  array<string, string>  $current
     * @param  array<string, string|null>  $changes
     * @return array<string, string>
     */
    public static function change(array $current, array $changes): array
    {
        foreach ($changes as $name => $value) {
            if ($value === null) {
                unset($current[$name]);
            } else {
                $current[(string) $name] = $value;
            }
        }
        ksort($current);

        return $current;
    }
}
