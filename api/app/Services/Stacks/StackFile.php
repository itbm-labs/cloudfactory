<?php

namespace App\Services\Stacks;

use App\Models\GitSource;
use App\Models\Network;
use App\Models\Website;
use App\Services\DatabaseEngines;
use App\Services\Networks;
use App\Validation\Input;
use App\Validation\InputRules;

/**
 * The structure of a stack file (docs/stacks.md, schema/stack.schema.json). Each value goes
 * through the input rules of schema/input-rules.json, as in the routes of the websites, the
 * database servers and the deploys. The errors go to the path of the value in the file. The
 * plan (Stacks) then checks the parts that need the database: the names, the images, the plans,
 * the references and the limits.
 */
final class StackFile
{
    /** The fields of the top level. An unknown field goes to the key "stack". */
    private const TOP = ['$schema', 'network', 'websites', 'databaseServers'];

    private const WEBSITE = ['kind', 'domain', 'runtime', 'image', 'plan', 'application', 'command', 'installCommand', 'documentRoot', 'environment', 'git'];

    private const RUNTIME = ['family', 'version'];

    private const GIT = ['repository', 'branch', 'webDirectory', 'trigger', 'checkMinutes', 'buildCommands', 'migrationCommand'];

    private const DATABASE_SERVER = ['engine', 'version', 'plan'];

    /**
     * The family of a runtime: the rule of the families of the images. /D: the file comes from
     * the raw body, so "$" must not match before a final line feed.
     */
    public const FAMILY = '/^[a-z0-9][a-z0-9-]{0,39}$/D';

    public const MEMBER_NAME_MESSAGE = 'Use 1 to 40 lower-case letters, digits and hyphens. Start with a letter, and end with a letter or a digit.';

    public ?string $network = null;

    /** @var array<string, array<string, mixed>> the websites by key, in the order of the file */
    public array $websites = [];

    /** @var array<string, array<string, mixed>> the database servers by key, in the order of the file */
    public array $databaseServers = [];

    /** @var array<string, mixed> the file as it came */
    private array $source = [];

    /** Never throws. All errors of the structure go to $errors, by path. */
    public static function parse(mixed $stack, Errors $errors): self
    {
        $file = new self;
        if (! is_array($stack) || ($stack !== [] && array_is_list($stack))) {
            $errors->add('stack', 'Send the stack file as a JSON object.');

            return $file;
        }
        // json_decode() gives INF for a number such as 1e400, and json_encode() then gives false.
        $json = json_encode($stack);
        if ($json === false) {
            $errors->add('stack', 'The stack file has a number that is too large.');

            return $file;
        }
        if (strlen($json) > Stacks::MAX_BYTES) {
            $errors->add('stack', 'The stack file is larger than 256 KiB.');

            return $file;
        }
        $file->source = $stack;
        foreach (array_keys($stack) as $field) {
            if (! in_array((string) $field, self::TOP, true)) {
                $errors->add('stack', "The stack file has no field {$field}. Remove it.");
            }
        }
        if (array_key_exists('$schema', $stack) && ! self::isString($stack['$schema'], 0, 200)) {
            $errors->add('$schema', 'Enter a text of up to 200 characters.');
        }
        if (array_key_exists('network', $stack)) {
            $network = $stack['network'];
            if (! is_string($network) || preg_match(Stacks::NETWORK_NAME, $network) !== 1) {
                $errors->add('network', 'Use lower-case letters, digits and "-", up to 40 characters.');
            } elseif ($network === Network::DEFAULT) {
                $errors->add('network', 'Each customer has the network "default". Use a different name.');
            } else {
                $file->network = $network;
            }
        }
        $websites = self::section($stack, 'websites', Stacks::MAX_WEBSITES, 'websites', $errors);
        $databaseServers = self::section($stack, 'databaseServers', Stacks::MAX_DATABASE_SERVERS, 'database servers', $errors);
        if ($websites === [] && $databaseServers === [] && ! $errors->has('websites') && ! $errors->has('databaseServers')) {
            $errors->add('stack', 'Add a website or a database server to the stack file.');
        }
        foreach ($websites as $key => $spec) {
            $key = (string) $key;
            if (self::member($key, $spec, "websites.{$key}", 'website', $errors)) {
                $file->websites[$key] = $spec;
                self::website($spec, "websites.{$key}", $errors);
            }
        }
        foreach ($databaseServers as $key => $spec) {
            $key = (string) $key;
            $path = "databaseServers.{$key}";
            if (in_array($key, Networks::RESERVED, true)) {
                $errors->add($path, 'Each website has this name for the database servers of its engine. Use a different name, for example mariadb-1.');

                continue;
            }
            if (array_key_exists($key, $websites)) {
                $errors->add($path, 'The stack has a website with this name. Give each member a different name.');

                continue;
            }
            if (self::member($key, $spec, $path, 'database server', $errors)) {
                $file->databaseServers[$key] = $spec;
                self::databaseServer($spec, $path, $errors);
            }
        }

        return $file;
    }

    /**
     * The file with each value of websites.*.environment.* replaced by null. The panel keeps
     * this form in projects.stack_source: the values are only in the websites, encrypted.
     *
     * @return array<string, mixed>
     */
    public function redacted(): array
    {
        $file = $this->source;
        foreach ($file['websites'] ?? [] as $key => $spec) {
            if (is_array($spec) && is_array($spec['environment'] ?? null)) {
                $file['websites'][$key]['environment'] = array_map(fn () => null, $spec['environment']);
            }
        }

        return self::objects($file);
    }

    /**
     * Gives an empty JSON object, not an empty list, for each object of a stored file: the
     * decoded JSON has an empty array for both.
     *
     * @param  array<string, mixed>  $file
     * @return array<string, mixed>
     */
    public static function objects(array $file): array
    {
        foreach (['websites', 'databaseServers'] as $section) {
            if (isset($file[$section]) && is_array($file[$section])) {
                foreach ($file[$section] as $key => $spec) {
                    foreach (['environment', 'runtime', 'git'] as $field) {
                        if (is_array($spec) && ($spec[$field] ?? null) === []) {
                            $file[$section][$key][$field] = (object) [];
                        }
                    }
                }
                if ($file[$section] === []) {
                    $file[$section] = (object) [];
                }
            }
        }

        return $file;
    }

    /** @return list<string> the keys of the websites and of the database servers */
    public function memberNames(): array
    {
        return [...array_map('strval', array_keys($this->websites)), ...array_map('strval', array_keys($this->databaseServers))];
    }

    /**
     * A section of members: a JSON object with the member names as keys.
     *
     * @return array<string|int, mixed>
     */
    private static function section(array $stack, string $field, int $max, string $what, Errors $errors): array
    {
        if (! array_key_exists($field, $stack)) {
            return [];
        }
        $section = $stack[$field];
        if (! is_array($section) || ($section !== [] && array_is_list($section))) {
            $errors->add($field, "Give the {$what} as a JSON object, with the name of each member as the key.");

            return [];
        }
        if (count($section) > $max) {
            $errors->add($field, "A stack file can have {$max} {$what}.");

            return [];
        }

        return $section;
    }

    /** Checks the name and the type of a member. True when the panel can read its fields. */
    private static function member(string $key, mixed $spec, string $path, string $what, Errors $errors): bool
    {
        if (preg_match(Stacks::MEMBER_NAME, $key) !== 1) {
            $errors->add($path, self::MEMBER_NAME_MESSAGE);

            return false;
        }
        if (! is_array($spec) || ($spec !== [] && array_is_list($spec))) {
            $errors->add($path, "Give the {$what} as a JSON object.");

            return false;
        }

        return true;
    }

    /** @param  array<string, mixed>  $spec */
    private static function website(array $spec, string $path, Errors $errors): void
    {
        self::unknown($spec, self::WEBSITE, $path, $errors);
        $kind = $spec['kind'] ?? null;
        if (! array_key_exists('kind', $spec)) {
            $errors->add("{$path}.kind", 'Give the kind of the website: public, private or worker.');
        } elseif (! in_array($kind, Website::KINDS, true)) {
            $errors->add("{$path}.kind", 'Use public, private or worker.');
        }
        if (array_key_exists('domain', $spec)) {
            if (! Input::valid('domain', $spec['domain'])) {
                $errors->add("{$path}.domain", InputRules::MESSAGES['domain']);
            } elseif ($kind !== null && $kind !== Website::PUBLIC) {
                $errors->add("{$path}.domain", 'Only a public website has a domain.');
            }
        } elseif ($kind === Website::PUBLIC) {
            $errors->add("{$path}.domain", 'A public website needs a domain.');
        }
        $hasRuntime = array_key_exists('runtime', $spec);
        $hasImage = array_key_exists('image', $spec);
        if ($hasRuntime && $hasImage) {
            $errors->add($path, 'Give runtime or image, not both.');
        } elseif (! $hasRuntime && ! $hasImage) {
            $errors->add($path, 'Give runtime or image: the runtime of the panel or a container image of the customer.');
        }
        if ($hasRuntime) {
            $runtime = $spec['runtime'];
            if (! is_array($runtime) || ($runtime !== [] && array_is_list($runtime))) {
                $errors->add("{$path}.runtime", 'Give the runtime as a JSON object with family and version.');
            } else {
                self::unknown($runtime, self::RUNTIME, "{$path}.runtime", $errors);
                if (! is_string($runtime['family'] ?? null) || preg_match(self::FAMILY, $runtime['family']) !== 1) {
                    $errors->add("{$path}.runtime.family", 'Enter the family of the runtime, for example frankenphp or node. Read GET /v1/runtime-images.');
                }
                if (! self::isString($runtime['version'] ?? null, 1, 16)) {
                    $errors->add("{$path}.runtime.version", 'Enter the version of the runtime as text, for example "8.4" or "24".');
                }
            }
        }
        if ($hasImage && ! self::isString($spec['image'], 1, 100)) {
            $errors->add("{$path}.image", 'Enter the name of a container image of the customer, of 1 to 100 characters.');
        }
        if (array_key_exists('plan', $spec) && ! self::isString($spec['plan'], 1, 100)) {
            $errors->add("{$path}.plan", 'Enter the name of a plan, of 1 to 100 characters.');
        }
        if (array_key_exists('application', $spec) && ! self::isString($spec['application'], 0, 100)) {
            $errors->add("{$path}.application", 'Enter a text of up to 100 characters.');
        }
        if (array_key_exists('command', $spec)) {
            if (! Input::valid('commandLine', $spec['command'])) {
                $errors->add("{$path}.command", InputRules::MESSAGES['commandLine']);
            }
        } elseif ($kind === Website::WORKER) {
            $errors->add("{$path}.command", 'A worker needs a start command.');
        }
        if (array_key_exists('installCommand', $spec) && $spec['installCommand'] !== '' && ! Input::valid('commandLine', $spec['installCommand'])) {
            $errors->add("{$path}.installCommand", InputRules::MESSAGES['commandLine']);
        }
        if (array_key_exists('documentRoot', $spec) && ($spec['documentRoot'] === '' || ! Input::valid('documentRoot', $spec['documentRoot']))) {
            $errors->add("{$path}.documentRoot", InputRules::MESSAGES['documentRoot']);
        }
        if (array_key_exists('environment', $spec)) {
            self::environment($spec['environment'], "{$path}.environment", $errors);
        }
        if (array_key_exists('git', $spec)) {
            self::git($spec['git'], "{$path}.git", $errors);
        }
    }

    private static function environment(mixed $environment, string $path, Errors $errors): void
    {
        if (! is_array($environment) || ($environment !== [] && array_is_list($environment))) {
            $errors->add($path, 'Give the environment variables as a JSON object: the name, then the value.');

            return;
        }
        if (count($environment) > InputRules::MAX_ENVIRONMENT_VARIABLES) {
            $errors->add($path, 'A website can have '.InputRules::MAX_ENVIRONMENT_VARIABLES.' environment variables.');

            return;
        }
        foreach ($environment as $name => $value) {
            $name = (string) $name;
            if (! Input::valid('envName', $name)) {
                $errors->add("{$path}.{$name}", InputRules::MESSAGES['envName']);

                continue;
            }
            if ($value === null) {
                continue;
            }
            // The message does not repeat the value: the rule "envValue" has "echo": false.
            if (! Input::valid('envValue', $value)) {
                $errors->add("{$path}.{$name}", InputRules::MESSAGES['envValue']);

                continue;
            }
            if (($error = References::scan($value)['error']) !== null) {
                $errors->add("{$path}.{$name}", $error);
            }
        }
    }

    private static function git(mixed $git, string $path, Errors $errors): void
    {
        if (! is_array($git) || ($git !== [] && array_is_list($git))) {
            $errors->add($path, 'Give the deploy settings as a JSON object.');

            return;
        }
        self::unknown($git, self::GIT, $path, $errors);
        if (! Input::valid('gitRepository', $git['repository'] ?? null)) {
            $errors->add("{$path}.repository", InputRules::MESSAGES['gitRepository']);
        }
        if (! Input::valid('gitBranch', $git['branch'] ?? null)) {
            $errors->add("{$path}.branch", InputRules::MESSAGES['gitBranch']);
        }
        if (array_key_exists('webDirectory', $git) && ($git['webDirectory'] === '' || ! Input::valid('documentRoot', $git['webDirectory']))) {
            $errors->add("{$path}.webDirectory", InputRules::MESSAGES['documentRoot']);
        }
        if (array_key_exists('trigger', $git) && ! in_array($git['trigger'], GitSource::TRIGGERS, true)) {
            $errors->add("{$path}.trigger", 'Use manual, webhook or schedule.');
        }
        if (array_key_exists('checkMinutes', $git) && (! is_int($git['checkMinutes']) || $git['checkMinutes'] < 1 || $git['checkMinutes'] > Stacks::MAX_CHECK_MINUTES)) {
            $errors->add("{$path}.checkMinutes", 'Enter a whole number from 1 to '.Stacks::MAX_CHECK_MINUTES.'.');
        }
        if (array_key_exists('buildCommands', $git)) {
            $commands = $git['buildCommands'];
            if (! is_array($commands) || ! array_is_list($commands)) {
                $errors->add("{$path}.buildCommands", 'Give the build commands as a JSON list.');
            } elseif (count($commands) > InputRules::MAX_BUILD_COMMANDS) {
                $errors->add("{$path}.buildCommands", 'A website can have '.InputRules::MAX_BUILD_COMMANDS.' build commands.');
            } else {
                foreach ($commands as $i => $command) {
                    if (! Input::valid('commandLine', $command)) {
                        $errors->add("{$path}.buildCommands.{$i}", InputRules::MESSAGES['commandLine']);
                    }
                }
            }
        }
        $migration = $git['migrationCommand'] ?? null;
        if ($migration !== null && $migration !== '' && ! Input::valid('commandLine', $migration)) {
            $errors->add("{$path}.migrationCommand", InputRules::MESSAGES['commandLine']);
        }
    }

    /** @param  array<string, mixed>  $spec */
    private static function databaseServer(array $spec, string $path, Errors $errors): void
    {
        self::unknown($spec, self::DATABASE_SERVER, $path, $errors);
        if (! array_key_exists('engine', $spec)) {
            $errors->add("{$path}.engine", 'Give the engine of the database server, for example mariadb.');
        } elseif (! in_array($spec['engine'], DatabaseEngines::all(), true)) {
            $errors->add("{$path}.engine", 'Use one of these engines: '.implode(', ', DatabaseEngines::all()).'.');
        }
        if (array_key_exists('version', $spec) && ! self::isString($spec['version'], 1, 16)) {
            $errors->add("{$path}.version", 'Enter the version as text, for example "8.4".');
        }
        if (array_key_exists('plan', $spec) && ! self::isString($spec['plan'], 1, 100)) {
            $errors->add("{$path}.plan", 'Enter the name of a plan, of 1 to 100 characters.');
        }
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  list<string>  $allowed
     */
    private static function unknown(array $spec, array $allowed, string $path, Errors $errors): void
    {
        foreach (array_keys($spec) as $field) {
            if (! in_array((string) $field, $allowed, true)) {
                $errors->add("{$path}.{$field}", "The stack file has no field {$field}. Remove it.");
            }
        }
    }

    /** True for a string of $min to $max characters. */
    private static function isString(mixed $value, int $min, int $max): bool
    {
        return is_string($value) && mb_strlen($value) >= $min && mb_strlen($value) <= $max && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1;
    }
}
