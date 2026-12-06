<?php

namespace App\Services\Packs;

use App\Validation\CronSchedule;
use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Validation\ValidationException;

/**
 * The object "app" of an app pack (cf-pack/3, cf-app/1, docs/packs.md). The agent reads the same
 * keys with the same rules (agent/internal/packs/app.go). The panel installs the app in a new
 * website with a built-in runtime, and the agent runs the commands of the app only in a
 * container of that website.
 */
final class AppManifest
{
    /** The version of the contract of an app pack. */
    public const CONTRACT = 'cf-app/1';

    /** The database engine of an app that keeps its data in its files. */
    public const ENGINE_NONE = 'none';

    /** The time in seconds that the agent waits for the health check, when the app gives none. */
    public const DEFAULT_START_TIMEOUT = '300';

    private const KEYS = ['contract', 'version', 'runtimes', 'databases', 'fields', 'secrets', 'minMemory', 'minDisk', 'documentRoot',
        'phpExtensions', 'archives', 'build', 'start', 'environment', 'setup', 'cron', 'backup', 'restore', 'adminPath', 'health',
        'healthContains', 'startTimeout'];

    /**
     * A placeholder: lower-case ASCII letters in braces, with one dot between two words. Other
     * text in braces stays as it is.
     */
    private const PLACEHOLDER = '/\{([a-z]+(?:\.[a-z]+)*)\}/';

    /**
     * Reads and checks the object app, and fills in the defaults: an app with no databases has
     * the engine "none", an archive has the path "." and the strip "0", the paths are "/", the
     * start timeout is 300 seconds, and an app with a PHP runtime has the document root "public".
     *
     * @param  list<string>  $errors
     * @return array{contract: string, version: string, runtimes: list<array{runtime: string, versions: list<string>}>,
     *     databases: list<array{engine: string, environment: array<string, string>}>, fields: list<string>, secrets: list<string>,
     *     minMemory: ?string, minDisk: ?string, documentRoot: ?string, phpExtensions: list<string>,
     *     archives: list<array{url: string, sha256: string, path: string, strip: string}>, build: list<string>, start: ?string,
     *     environment: array<string, string>, setup: list<string>, cron: list<array{schedule: string, command: string}>,
     *     backup: list<string>, restore: list<string>, adminPath: string, health: string, healthContains: ?string, startTimeout: string}
     *
     * @throws ValidationException
     */
    public static function parse(mixed $value, array &$errors): array
    {
        if (! is_object($value)) {
            self::fail('app is not a JSON object.');
        }
        $contract = property_exists($value, 'contract') ? $value->contract : '';
        if (! is_string($contract)) {
            self::fail('app.contract: the value must be a string.');
        }
        if ($contract !== self::CONTRACT) {
            self::fail("The app contract \"{$contract}\" is not known. This panel reads \"".self::CONTRACT.'".');
        }
        $fields = self::object($value, 'app', self::KEYS);
        $app = ['contract' => $contract];
        foreach (['version', 'minMemory', 'minDisk', 'documentRoot', 'start', 'adminPath', 'health', 'healthContains', 'startTimeout'] as $key) {
            $app[$key] = null;
            if (property_exists($fields, $key)) {
                $s = self::string($fields->{$key}, "app.{$key}", $errors);
                if ($s === '') {
                    $errors[] = "app.{$key} cannot be empty.";
                }
                $app[$key] = $s;
            }
        }
        if (! property_exists($fields, 'version')) {
            $errors[] = 'app.version is necessary.';
        } elseif ($app['version'] !== null && $app['version'] !== '' && ! Input::valid('packImageVersion', $app['version'])) {
            $errors[] = 'app.version: '.InputRules::MESSAGES['packImageVersion'];
        }

        // The runtimes.
        $app['runtimes'] = [];
        if (! property_exists($fields, 'runtimes')) {
            $errors[] = 'app.runtimes is necessary.';
        } else {
            foreach (self::objects($fields->runtimes, 'app.runtimes', 1, count(InputRules::APP_RUNTIMES), $errors) as $n => $item) {
                $runtime = self::runtime($item, "app.runtimes[{$n}]", $errors);
                if ($runtime === null) {
                    continue;
                }
                if (in_array($runtime['runtime'], array_column($app['runtimes'], 'runtime'), true)) {
                    $errors[] = "The runtime \"{$runtime['runtime']}\" is in app.runtimes two times.";
                }
                $app['runtimes'][] = $runtime;
            }
        }
        $php = self::isPhp($app);
        foreach ($app['runtimes'] as $runtime) {
            if (in_array($runtime['runtime'], InputRules::PHP_RUNTIMES, true) !== $php || (! $php && count($app['runtimes']) > 1)) {
                $errors[] = 'app.runtimes: give PHP runtimes only, or one runtime: node or python.';
                break;
            }
        }

        // The values that the panel asks for or makes. The placeholders of the environment need
        // them.
        $app['fields'] = [];
        if (property_exists($fields, 'fields')) {
            $app['fields'] = self::strings($fields->fields, 'app.fields', 0, count(InputRules::APP_FIELDS), $errors);
            self::inSet('app.fields', $app['fields'], InputRules::APP_FIELDS, 'field', $errors);
        }
        $app['secrets'] = [];
        if (property_exists($fields, 'secrets')) {
            $app['secrets'] = self::strings($fields->secrets, 'app.secrets', 0, InputRules::MAX_APP_SECRETS, $errors);
            foreach ($app['secrets'] as $secret) {
                if (! Input::valid('appSecretName', $secret)) {
                    $errors[] = 'app.secrets: '.InputRules::MESSAGES['appSecretName'];
                }
            }
            self::unique('app.secrets', $app['secrets'], $errors);
        }

        // The settings of the website.
        foreach (['minMemory' => 'appMemory', 'minDisk' => 'appDisk'] as $key => $rule) {
            if ($app[$key] !== null && $app[$key] !== '' && ! Input::valid($rule, $app[$key])) {
                $errors[] = "app.{$key}: ".InputRules::MESSAGES[$rule];
            }
        }
        if (property_exists($fields, 'documentRoot') && ! $php) {
            $errors[] = 'app.documentRoot is for a PHP runtime only.';
        } elseif ($app['documentRoot'] !== null && $app['documentRoot'] !== '' && ! Input::valid('appDirectory', $app['documentRoot'])) {
            $errors[] = 'app.documentRoot: '.InputRules::MESSAGES['appDirectory'];
        } elseif ($app['documentRoot'] === null && $php) {
            $app['documentRoot'] = 'public';
        }
        $app['phpExtensions'] = [];
        if (property_exists($fields, 'phpExtensions')) {
            if (! $php) {
                $errors[] = 'app.phpExtensions is for a PHP runtime only.';
            }
            $app['phpExtensions'] = self::strings($fields->phpExtensions, 'app.phpExtensions', 0, count(InputRules::APP_PHP_EXTENSIONS), $errors);
            self::inSet('app.phpExtensions', $app['phpExtensions'], InputRules::APP_PHP_EXTENSIONS, 'PHP extension', $errors);
        }

        // The environment and the database engines. A database placeholder needs a database: it
        // is in the environment of an engine that is not "none", or in the environment of the app
        // when no engine is "none".
        $app['databases'] = [['engine' => self::ENGINE_NONE, 'environment' => []]];
        if (property_exists($fields, 'databases')) {
            $app['databases'] = [];
            foreach (self::objects($fields->databases, 'app.databases', 1, InputRules::MAX_APP_ENGINES, $errors) as $n => $item) {
                $database = self::database($app, $item, "app.databases[{$n}]", $errors);
                if (in_array($database['engine'], array_column($app['databases'], 'engine'), true)) {
                    $errors[] = "The engine \"{$database['engine']}\" is in app.databases two times.";
                }
                $app['databases'][] = $database;
            }
        }
        $none = $app['databases'] === [] || in_array(self::ENGINE_NONE, array_column($app['databases'], 'engine'), true);
        $app['environment'] = property_exists($fields, 'environment') ? self::environment($app, $fields->environment, 'app.environment', ! $none, $errors) : [];
        foreach ($app['databases'] as $n => $database) {
            $names = count(array_unique([...array_keys($app['environment']), ...array_keys($database['environment'])]));
            if ($names > InputRules::MAX_APP_ENVIRONMENT) {
                $errors[] = sprintf('app.databases[%d]: the website gets %d environment variables with this engine. The limit is %d.', $n, $names, InputRules::MAX_APP_ENVIRONMENT);
            }
        }

        // The files and the commands.
        $app['archives'] = [];
        if (property_exists($fields, 'archives')) {
            foreach (self::objects($fields->archives, 'app.archives', 0, InputRules::MAX_APP_ARCHIVES, $errors) as $n => $item) {
                $app['archives'][] = self::archive($item, "app.archives[{$n}]", $errors);
            }
        }
        foreach (['build' => InputRules::MAX_APP_COMMANDS, 'setup' => InputRules::MAX_APP_COMMANDS,
            'backup' => InputRules::MAX_APP_HOOK_COMMANDS, 'restore' => InputRules::MAX_APP_HOOK_COMMANDS] as $key => $max) {
            $app[$key] = self::commands($fields, $key, $max, $errors);
        }
        if ($php && property_exists($fields, 'start')) {
            $errors[] = 'app.start is for node and python only: a PHP website has no start command.';
        } elseif (! $php && ! property_exists($fields, 'start') && $app['runtimes'] !== []) {
            $errors[] = 'app.start is necessary for node and python.';
        } elseif ($app['start'] !== null && $app['start'] !== '' && ! Input::valid('commandLine', $app['start'])) {
            $errors[] = 'app.start: '.InputRules::MESSAGES['commandLine'];
        }
        if (array_intersect(['adminUser', 'adminEmail'], $app['fields']) !== [] && $app['setup'] === []) {
            $errors[] = 'app.setup: an app with the field adminUser or adminEmail makes the administrator in setup.';
        }
        $app['cron'] = [];
        if (property_exists($fields, 'cron')) {
            foreach (self::objects($fields->cron, 'app.cron', 0, InputRules::MAX_APP_CRON_JOBS, $errors) as $n => $item) {
                $app['cron'][] = self::cron($item, "app.cron[{$n}]", $errors);
            }
        }

        // The checks of the agent.
        foreach (['adminPath', 'health'] as $key) {
            if ($app[$key] === null) {
                $app[$key] = '/';
            } elseif ($app[$key] !== '' && ! Input::valid('appUrlPath', $app[$key])) {
                $errors[] = "app.{$key}: ".InputRules::MESSAGES['appUrlPath'];
            }
        }
        if ($app['healthContains'] !== null && $app['healthContains'] !== '' && ! Input::valid('appHealthText', $app['healthContains'])) {
            $errors[] = 'app.healthContains: '.InputRules::MESSAGES['appHealthText'];
        }
        if ($app['startTimeout'] === null) {
            $app['startTimeout'] = self::DEFAULT_START_TIMEOUT;
        } elseif ($app['startTimeout'] !== '' && ! Input::valid('appStartTimeout', $app['startTimeout'])) {
            $errors[] = 'app.startTimeout: '.InputRules::MESSAGES['appStartTimeout'];
        }

        // The keys in the order of the contract.
        return array_replace(array_fill_keys(self::KEYS, null), $app);
    }

    /**
     * The app for an answer of the API: the environment is a JSON object, also when it is
     * empty.
     *
     * @param  array<string, mixed>|null  $app
     * @return array<string, mixed>|null
     */
    public static function forApi(?array $app): ?array
    {
        if ($app === null) {
            return null;
        }
        $databases = array_map(fn ($d) => [...$d, 'environment' => (object) $d['environment']], $app['databases']);

        return [...$app, 'databases' => $databases, 'environment' => (object) $app['environment']];
    }

    /**
     * True when the runtimes of the app are PHP runtimes.
     *
     * @param  array<string, mixed>  $app
     */
    public static function isPhp(array $app): bool
    {
        return in_array($app['runtimes'][0]['runtime'] ?? null, InputRules::PHP_RUNTIMES, true);
    }

    /**
     * @param  list<string>  $errors
     * @return array{runtime: string, versions: list<string>}|null
     */
    private static function runtime(mixed $value, string $what, array &$errors): ?array
    {
        $fields = self::object($value, $what, ['runtime', 'versions']);
        $out = ['runtime' => '', 'versions' => []];
        if (! property_exists($fields, 'runtime')) {
            $errors[] = "{$what}.runtime is necessary.";
        } else {
            $out['runtime'] = self::string($fields->runtime, "{$what}.runtime", $errors);
            if (! in_array($out['runtime'], InputRules::APP_RUNTIMES, true)) {
                $errors[] = "{$what}.runtime: the runtime \"{$out['runtime']}\" is not known. Use one of ".implode(', ', InputRules::APP_RUNTIMES).'.';
            }
        }
        if (! property_exists($fields, 'versions')) {
            $errors[] = "{$what}.versions is necessary.";
        } else {
            $out['versions'] = self::strings($fields->versions, "{$what}.versions", 1, InputRules::MAX_APP_RUNTIME_VERSIONS, $errors);
            $php = in_array($out['runtime'], InputRules::PHP_RUNTIMES, true);
            foreach ($out['versions'] as $version) {
                if (! Input::valid($php ? 'phpVersion' : 'packImageVersion', $version)) {
                    $errors[] = "{$what}.versions: ".InputRules::MESSAGES[$php ? 'phpVersion' : 'packImageVersion'];
                }
            }
            self::unique("{$what}.versions", $out['versions'], $errors);
        }

        return $out;
    }

    /**
     * One database engine of the app: a built-in engine, "none" or the name of a database pack.
     *
     * @param  array<string, mixed>  $app
     * @param  list<string>  $errors
     * @return array{engine: string, environment: array<string, string>}
     */
    private static function database(array $app, mixed $value, string $what, array &$errors): array
    {
        $fields = self::object($value, $what, ['engine', 'environment']);
        $out = ['engine' => '', 'environment' => []];
        if (! property_exists($fields, 'engine')) {
            $errors[] = "{$what}.engine is necessary.";
        } else {
            $out['engine'] = self::string($fields->engine, "{$what}.engine", $errors);
            $pack = Input::valid('packSlug', $out['engine']) && ! in_array($out['engine'], InputRules::RESERVED_RUNTIME_NAMES, true);
            if (! in_array($out['engine'], InputRules::APP_DATABASES, true) && ! $pack) {
                $errors[] = "{$what}.engine: use mariadb, postgresql, none or the name of a database pack, not \"{$out['engine']}\".";
            }
        }
        if (property_exists($fields, 'environment')) {
            $out['environment'] = self::environment($app, $fields->environment, "{$what}.environment", $out['engine'] !== self::ENGINE_NONE, $errors);
        }

        return $out;
    }

    /**
     * @param  list<string>  $errors
     * @return array{url: string, sha256: string, path: string, strip: string}
     */
    private static function archive(mixed $value, string $what, array &$errors): array
    {
        $fields = self::object($value, $what, ['url', 'sha256', 'path', 'strip']);
        $out = ['url' => '', 'sha256' => '', 'path' => '.', 'strip' => '0'];
        foreach (['url' => 'appArchiveUrl', 'sha256' => 'sha256', 'path' => 'appDirectory', 'strip' => 'appStrip'] as $key => $rule) {
            if (! property_exists($fields, $key)) {
                if ($key === 'url' || $key === 'sha256') {
                    $errors[] = "{$what}.{$key} is necessary.";
                }

                continue;
            }
            $out[$key] = self::string($fields->{$key}, "{$what}.{$key}", $errors);
            if (! Input::valid($rule, $out[$key])) {
                $errors[] = "{$what}.{$key}: ".InputRules::MESSAGES[$rule];
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $errors
     * @return array{schedule: string, command: string}
     */
    private static function cron(mixed $value, string $what, array &$errors): array
    {
        $fields = self::object($value, $what, ['schedule', 'command']);
        $out = ['schedule' => '', 'command' => ''];
        foreach (['schedule' => 'appCronSchedule', 'command' => 'commandLine'] as $key => $rule) {
            if (! property_exists($fields, $key)) {
                $errors[] = "{$what}.{$key} is necessary.";

                continue;
            }
            $out[$key] = self::string($fields->{$key}, "{$what}.{$key}", $errors);
            if ($out[$key] !== '' && ! Input::valid($rule, $out[$key])) {
                $errors[] = "{$what}.{$key}: ".InputRules::MESSAGES[$rule];
            } elseif ($key === 'schedule' && $out[$key] !== '' && ($error = CronSchedule::error($out[$key])) !== null) {
                // The panel adds the cron job to the website, and the agent refuses a range that goes down.
                $errors[] = "{$what}.schedule: {$error}";
            }
        }

        return $out;
    }

    /**
     * Reads environment variables of the app and checks their placeholders. With $database
     * false, a database placeholder other than {database.engine} is an error.
     *
     * @param  array<string, mixed>  $app
     * @param  list<string>  $errors
     * @return array<string, string>
     */
    private static function environment(array $app, mixed $value, string $what, bool $database, array &$errors): array
    {
        if (! is_object($value)) {
            $errors[] = "{$what} is not a JSON object.";

            return [];
        }
        $vars = get_object_vars($value);
        if (count($vars) > InputRules::MAX_APP_ENVIRONMENT) {
            $errors[] = sprintf('%s can have %d variables, not %d.', $what, InputRules::MAX_APP_ENVIRONMENT, count($vars));

            return [];
        }
        $env = [];
        foreach ($vars as $name => $s) {
            $name = (string) $name;
            $key = "{$what}.{$name}";
            $s = self::string($s, $key, $errors);
            foreach (['appEnvName' => $name, 'appEnvValue' => $s] as $rule => $text) {
                if (! Input::valid($rule, $text)) {
                    $errors[] = "{$key}: ".InputRules::MESSAGES[$rule];
                }
            }
            preg_match_all(self::PLACEHOLDER, $s, $found);
            if (count($found[1]) > InputRules::MAX_APP_ENV_PLACEHOLDERS) {
                $errors[] = sprintf('%s has %d placeholders. The limit is %d.', $key, count($found[1]), InputRules::MAX_APP_ENV_PLACEHOLDERS);
            }
            foreach ($found[1] as $placeholder) {
                $error = self::placeholder($app, $placeholder, $database);
                if ($error !== null) {
                    $errors[] = "{$key}: {$error}";
                }
            }
            $env[$name] = $s;
        }

        return $env;
    }

    /**
     * Checks one placeholder of the environment, for example "database.host".
     *
     * @param  array<string, mixed>  $app
     */
    private static function placeholder(array $app, string $name, bool $database): ?string
    {
        if (str_starts_with($name, 'secret.')) {
            $secret = substr($name, strlen('secret.'));

            return in_array($secret, $app['secrets'], true) ? null : "the placeholder {{$name}} needs the name \"{$secret}\" in app.secrets.";
        }

        return match (true) {
            ! in_array($name, InputRules::APP_PLACEHOLDERS, true) => "the placeholder {{$name}} is not known.",
            in_array($name, ['locale', 'timezone'], true) && ! in_array($name, $app['fields'], true) => "the placeholder {{$name}} needs the field \"{$name}\" in app.fields.",
            str_starts_with($name, 'database.') && $name !== 'database.engine' && ! $database => "the placeholder {{$name}} needs a database: put it in the environment of an engine that is not none.",
            default => null,
        };
    }

    /**
     * @param  list<string>  $errors
     * @return list<string>
     */
    private static function commands(object $fields, string $key, int $max, array &$errors): array
    {
        if (! property_exists($fields, $key)) {
            return [];
        }
        $list = self::strings($fields->{$key}, "app.{$key}", 0, $max, $errors);
        foreach ($list as $n => $command) {
            if (! Input::valid('commandLine', $command)) {
                $errors[] = "app.{$key}[{$n}]: ".InputRules::MESSAGES['commandLine'];
            }
        }

        return $list;
    }

    /**
     * A list of JSON values. The caller reads each object.
     *
     * @param  list<string>  $errors
     * @return list<mixed>
     */
    private static function objects(mixed $value, string $what, int $min, int $max, array &$errors): array
    {
        if (! is_array($value)) {
            $errors[] = "{$what} must be a list.";

            return [];
        }
        if (count($value) < $min || count($value) > $max) {
            $errors[] = "{$what} has {$min} to {$max} values, not ".count($value).'.';

            return [];
        }

        return array_values($value);
    }

    /**
     * A list of strings.
     *
     * @param  list<string>  $errors
     * @return list<string>
     */
    private static function strings(mixed $value, string $what, int $min, int $max, array &$errors): array
    {
        $out = [];
        foreach (self::objects($value, $what, $min, $max, $errors) as $n => $item) {
            if (! is_string($item)) {
                $errors[] = "{$what}[{$n}]: the value must be a string.";

                return [];
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @param  list<string>  $list
     * @param  list<string>  $set
     * @param  list<string>  $errors
     */
    private static function inSet(string $what, array $list, array $set, string $name, array &$errors): void
    {
        foreach ($list as $s) {
            if (! in_array($s, $set, true)) {
                $errors[] = "{$what}: the {$name} \"{$s}\" is not known. Use one of ".implode(', ', $set).'.';
            }
        }
        self::unique($what, $list, $errors);
    }

    /**
     * @param  list<string>  $list
     * @param  list<string>  $errors
     */
    private static function unique(string $what, array $list, array &$errors): void
    {
        if (count(array_unique($list)) !== count($list)) {
            $errors[] = "{$what}: a value is in the list two times.";
        }
    }

    /** @param  list<string>  $errors */
    private static function string(mixed $value, string $what, array &$errors): string
    {
        if (! is_string($value)) {
            $errors[] = "{$what}: the value must be a string.";

            return '';
        }

        return $value;
    }

    /**
     * Checks a JSON object and its keys.
     *
     * @param  list<string>  $known
     */
    private static function object(mixed $value, string $what, array $known): object
    {
        if (! is_object($value)) {
            self::fail("{$what} is not a JSON object.");
        }
        $unknown = array_values(array_filter(array_keys(get_object_vars($value)), fn ($k) => ! in_array($k, $known, true) && ! str_starts_with((string) $k, 'x-')));
        if ($unknown !== []) {
            sort($unknown);
            self::fail("{$what} has the key \"{$unknown[0]}\", which the contract does not have. The pack may need a later release of Cloudfactory.");
        }

        return $value;
    }

    /** @throws ValidationException */
    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['manifest' => $message]);
    }
}
