<?php

namespace App\Services\Packs;

use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Validation\ValidationException;

/**
 * The manifest of a pack (pack.json, docs/packs.md). The contracts "cf-pack/1", "cf-pack/2"
 * and "cf-pack/3" are stable: the panel and the agent read the same keys with the same rules
 * (agent/internal/packs). A key that the contract does not have is an error, except a key that
 * starts with "x-", so that the panel never ignores a key of a later contract.
 *
 * cf-pack/1 has the kind "runtime". The runtime contract gives the keys of the runtime object.
 * A pack with "cf-runtime/1" adds a new runtime. A pack with "cf-php/1" adds versions of PHP to
 * a built-in PHP runtime.
 *
 * cf-pack/2 has the keys of cf-pack/1 and the kind "database". A database pack has the object
 * "database" (cf-database/1) in the place of "runtime", and adds a database engine.
 *
 * cf-pack/3 has the keys of cf-pack/2 and the kind "app". An app pack has the object "app"
 * (cf-app/1, AppManifest) and no runtime, no database and no images: the panel installs the
 * app in a new website with a built-in runtime.
 *
 * The panel reads the manifest only as data. It never runs a program that a manifest names.
 * The commands of an app pack run only in a container of a website, when the panel installs
 * the app.
 */
class PackManifest
{
    /** The first version of the manifest format. It has only the kind "runtime". */
    public const CONTRACT = 'cf-pack/1';

    /** The second version of the manifest format: cf-pack/1 and the kind "database". */
    public const CONTRACT_2 = 'cf-pack/2';

    /** The third version of the manifest format: cf-pack/2 and the kind "app". */
    public const CONTRACT_3 = 'cf-pack/3';

    /**
     * The version of the contract between the agent and the image of a database pack: the
     * image has the program /cf/manage.
     */
    public const DATABASE_CONTRACT = 'cf-database/1';

    /** The version of the contract between the agent and the image of a runtime pack. */
    public const RUNTIME_CONTRACT = 'cf-runtime/1';

    /**
     * The version of the contract between the agent and the image of a PHP pack. A PHP pack
     * adds versions of PHP to a built-in PHP runtime (runtime.family), and its images do what
     * the images of that runtime do.
     */
    public const PHP_CONTRACT = 'cf-php/1';

    /** A pack that adds a website runtime or versions of PHP. The only kind of cf-pack/1. */
    public const KIND_RUNTIME = 'runtime';

    /** A pack that adds a database engine (cf-pack/2). */
    public const KIND_DATABASE = 'database';

    /** A pack that adds an app that the panel installs in a new website (cf-pack/3). */
    public const KIND_APP = 'app';

    /** The largest number of levels of objects and lists in a manifest. The agent has the same limit. */
    public const MAX_DEPTH = 16;

    /** The only runtime type of cf-runtime/1: the image runs the start command of the website. */
    public const TYPE_APP = 'app';

    private const TOP = ['contract', 'kind', 'slug', 'name', 'version', 'publisher', 'description', 'runtime', 'images'];

    /** The keys of the runtime object for each runtime contract. */
    private const RUNTIME = [
        self::RUNTIME_CONTRACT => ['contract', 'type', 'defaultCommand', 'defaultInstall'],
        self::PHP_CONTRACT => ['contract', 'family'],
    ];

    private const IMAGE = ['version', 'ref', 'digest', 'supportEndsAt'];

    private const DATABASE = ['contract', 'port', 'dataDir'];

    /**
     * Reads and checks a manifest. The result has only the keys of the contract.
     *
     * @return array{contract: string, kind: string, slug: string, name: string, version: string, publisher: string, description: string,
     *     runtime: array{contract: string, type: string, defaultCommand: string, defaultInstall: string, family: string},
     *     database: ?array{contract: string, port: int, dataDir: string},
     *     app: ?array<string, mixed>,
     *     images: list<array{version: string, ref: string, repository: string, tag: string, digest: string, supportEndsAt: ?string}>}
     *
     * @throws ValidationException
     */
    public static function parse(string $raw): array
    {
        if (strlen($raw) > InputRules::MAX_PACK_MANIFEST_BYTES) {
            self::fail(sprintf('The manifest has %d bytes. The limit is %d.', strlen($raw), InputRules::MAX_PACK_MANIFEST_BYTES));
        }
        $decoded = json_decode($raw, false, self::MAX_DEPTH + 1);
        // The contract gives the keys of the manifest. cf-pack/2 adds the key database, and
        // cf-pack/3 adds the key app.
        $contract = is_object($decoded) ? ($decoded->contract ?? null) : null;
        $top = self::object($decoded, 'The manifest', match ($contract) {
            self::CONTRACT_2 => [...self::TOP, 'database'],
            self::CONTRACT_3 => [...self::TOP, 'database', 'app'],
            default => self::TOP,
        });
        $errors = [];
        $m = [];
        foreach (['contract', 'kind', 'slug', 'name', 'version', 'publisher', 'description'] as $key) {
            $m[$key] = self::string($top, $key, $key, $errors);
        }
        if (! in_array($m['contract'], [self::CONTRACT, self::CONTRACT_2, self::CONTRACT_3], true)) {
            self::fail("The contract \"{$m['contract']}\" is not known. This panel reads \"".self::CONTRACT.'", "'.self::CONTRACT_2.'" and "'.self::CONTRACT_3.'".');
        }
        if ($m['kind'] === self::KIND_DATABASE && $m['contract'] === self::CONTRACT) {
            self::fail('A database pack needs the contract "'.self::CONTRACT_2.'" or "'.self::CONTRACT_3.'".');
        }
        if ($m['kind'] === self::KIND_APP && $m['contract'] !== self::CONTRACT_3) {
            self::fail('An app pack needs the contract "'.self::CONTRACT_3.'".');
        }
        if (! in_array($m['kind'], [self::KIND_RUNTIME, self::KIND_DATABASE, self::KIND_APP], true)) {
            self::fail("The kind \"{$m['kind']}\" is not known. Use \"".self::KIND_RUNTIME.'", "'.self::KIND_DATABASE.'" or "'.self::KIND_APP.'".');
        }
        $database = $m['kind'] === self::KIND_DATABASE;
        if (! Input::valid('packSlug', $m['slug'])) {
            $errors[] = 'slug: '.InputRules::MESSAGES['packSlug'];
        } elseif (in_array($m['slug'], InputRules::RESERVED_RUNTIME_NAMES, true)) {
            $errors[] = "The pack name \"{$m['slug']}\" is the name of a built-in runtime.";
        }
        if (! Input::valid('packVersion', $m['version'])) {
            $errors[] = 'version: '.InputRules::MESSAGES['packVersion'];
        }
        self::text('name', $m['name'], 1, 60, $errors);
        self::text('publisher', $m['publisher'], 1, 100, $errors);
        self::text('description', $m['description'], 0, 500, $errors);
        if (property_exists($top, 'app') && $m['kind'] !== self::KIND_APP) {
            $errors[] = "A {$m['kind']} pack cannot have the key app.";
        }

        $m['runtime'] = ['contract' => '', 'type' => '', 'defaultCommand' => '', 'defaultInstall' => '', 'family' => ''];
        $m['database'] = null;
        $m['app'] = null;
        $m['images'] = [];
        if ($m['kind'] === self::KIND_APP) {
            // An app uses the runtime images of the panel. It has no runtime, no engine and no
            // images of its own.
            foreach (['runtime', 'database', 'images'] as $key) {
                if (property_exists($top, $key)) {
                    $errors[] = "An app pack cannot have the key {$key}.";
                }
            }
            if (in_array($m['slug'], InputRules::RESERVED_APP_NAMES, true)) {
                $errors[] = "The pack name \"{$m['slug']}\" is the name of an app of the panel.";
            }
            if (! property_exists($top, 'app')) {
                $errors[] = 'An app pack needs the key app.';
            } else {
                $m['app'] = AppManifest::parse($top->app, $errors);
            }
            if ($errors !== []) {
                throw ValidationException::withMessages(['manifest' => $errors]);
            }

            return $m;
        }
        if ($database) {
            if (property_exists($top, 'runtime')) {
                $errors[] = 'A database pack cannot have the key runtime.';
            }
            if (! property_exists($top, 'database')) {
                $errors[] = 'A database pack needs the key database.';
            } else {
                $m['database'] = self::database($top->database, $errors);
            }
        } elseif (property_exists($top, 'database')) {
            $errors[] = 'A runtime pack cannot have the key database.';
        }
        // A database pack has no runtime.
        if (! $database && ! property_exists($top, 'runtime')) {
            $errors[] = 'A runtime pack needs the key runtime.';
        } elseif (! $database && ! is_object($top->runtime)) {
            $errors[] = 'runtime is not a JSON object.';
        } elseif (! $database) {
            $m['runtime']['contract'] = self::string($top->runtime, 'contract', 'runtime.contract', $errors);
            $known = self::RUNTIME[$m['runtime']['contract']] ?? null;
            if ($known === null) {
                $errors[] = "The runtime contract \"{$m['runtime']['contract']}\" is not known. This panel reads \"".self::RUNTIME_CONTRACT.'" and "'.self::PHP_CONTRACT.'".';
            } else {
                $runtime = self::object($top->runtime, 'runtime', $known);
                foreach (array_diff($known, ['contract']) as $key) {
                    $m['runtime'][$key] = self::string($runtime, $key, "runtime.{$key}", $errors);
                }
            }
            if ($m['runtime']['contract'] === self::RUNTIME_CONTRACT) {
                if ($m['runtime']['type'] !== self::TYPE_APP) {
                    $errors[] = "The runtime type \"{$m['runtime']['type']}\" is not known. ".self::RUNTIME_CONTRACT.' has only the type "'.self::TYPE_APP.'".';
                }
                self::command('runtime.defaultCommand', $m['runtime']['defaultCommand'], true, $errors);
                self::command('runtime.defaultInstall', $m['runtime']['defaultInstall'], false, $errors);
            } elseif ($m['runtime']['contract'] === self::PHP_CONTRACT && ! in_array($m['runtime']['family'], InputRules::PHP_RUNTIMES, true)) {
                $errors[] = "runtime.family: the runtime \"{$m['runtime']['family']}\" is not a built-in PHP runtime. Use one of ".implode(', ', InputRules::PHP_RUNTIMES).'.';
            }
        }
        $php = $m['runtime']['contract'] === self::PHP_CONTRACT;

        $images = $top->images ?? null;
        if (! is_array($images)) {
            $errors[] = 'images must be a list.';
            $images = [];
        } elseif ($images === [] || count($images) > InputRules::MAX_PACK_IMAGES) {
            $errors[] = sprintf('A pack has 1 to %d images, not %d.', InputRules::MAX_PACK_IMAGES, count($images));
        }
        $seen = [];
        foreach (array_values($images) as $n => $value) {
            $what = "images[{$n}]";
            if (! is_object($value)) {
                $errors[] = "{$what} is not a JSON object.";

                continue;
            }
            $fields = self::object($value, $what, self::IMAGE);
            $img = [];
            foreach (self::IMAGE as $key) {
                $img[$key] = self::string($fields, $key, "{$what}.{$key}", $errors);
            }
            if (! Input::valid('packImageVersion', $img['version'])) {
                $errors[] = "{$what}.version: ".InputRules::MESSAGES['packImageVersion'];
            } elseif ($php && ! Input::valid('phpVersion', $img['version'])) {
                // The agent writes the php.ini file of a website for this version of PHP.
                $errors[] = "{$what}.version: ".InputRules::MESSAGES['phpVersion'];
            }
            if (! Input::valid('image', $img['ref'])) {
                $errors[] = "{$what}.ref: ".InputRules::MESSAGES['image'];
            }
            if ($img['digest'] === '') {
                $errors[] = "{$what} needs a digest.";
            } elseif (! Input::valid('digest', $img['digest'])) {
                $errors[] = "{$what}.digest: ".InputRules::MESSAGES['digest'];
            }
            if ($img['supportEndsAt'] !== '' && ! self::date($img['supportEndsAt'])) {
                $errors[] = "{$what}.supportEndsAt must be a date such as 2026-08-31.";
            }
            if (isset($seen[$img['version']])) {
                $errors[] = "The version \"{$img['version']}\" is in the pack two times.";
            }
            $seen[$img['version']] = true;
            $repository = self::repository($img['ref']);
            $m['images'][] = [
                'version' => $img['version'], 'ref' => $img['ref'], 'repository' => $repository,
                'tag' => (string) substr($img['ref'], strlen($repository) + 1), 'digest' => $img['digest'],
                'supportEndsAt' => $img['supportEndsAt'] === '' ? null : $img['supportEndsAt'],
            ];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages(['manifest' => $errors]);
        }

        return $m;
    }

    /**
     * True when the pack adds versions of PHP to a built-in PHP runtime (cf-php/1). Such a pack
     * adds no runtime of its own.
     *
     * @param  array<string, mixed>  $spec  The result of parse.
     */
    public static function isPhp(array $spec): bool
    {
        return ($spec['runtime']['contract'] ?? null) === self::PHP_CONTRACT;
    }

    /** True when the pack adds a database engine (cf-pack/2, cf-database/1). */
    public static function isDatabase(array $spec): bool
    {
        return ($spec['kind'] ?? null) === self::KIND_DATABASE && is_array($spec['database'] ?? null);
    }

    /** True when the pack adds an app (cf-pack/3, cf-app/1). */
    public static function isApp(array $spec): bool
    {
        return ($spec['kind'] ?? null) === self::KIND_APP && is_array($spec['app'] ?? null);
    }

    /**
     * Reads and checks the database object of a database pack.
     *
     * @param  list<string>  $errors
     * @return array{contract: string, port: int, dataDir: string}
     */
    private static function database(mixed $value, array &$errors): array
    {
        if (! is_object($value)) {
            self::fail('database is not a JSON object.');
        }
        $contract = self::string($value, 'contract', 'database.contract', $errors);
        if ($contract !== self::DATABASE_CONTRACT) {
            self::fail("The database contract \"{$contract}\" is not known. This panel reads \"".self::DATABASE_CONTRACT.'".');
        }
        $fields = self::object($value, 'database', self::DATABASE);
        $out = ['contract' => $contract, 'port' => 0, 'dataDir' => ''];
        foreach (['port', 'dataDir'] as $key) {
            if (! property_exists($fields, $key)) {
                $errors[] = "database.{$key} is necessary.";
            }
        }
        $port = self::string($fields, 'port', 'database.port', $errors);
        if ($port !== '') {
            if (! Input::valid('packPort', $port) || (int) $port < 1024 || (int) $port > 65535) {
                $errors[] = 'database.port: '.InputRules::MESSAGES['packPort'];
            } else {
                $out['port'] = (int) $port;
            }
        }
        $dir = self::string($fields, 'dataDir', 'database.dataDir', $errors);
        if ($dir !== '') {
            if (! Input::valid('packDataDir', $dir)) {
                $errors[] = 'database.dataDir: '.InputRules::MESSAGES['packDataDir'];
            } elseif (in_array(explode('/', $dir)[1], InputRules::RESERVED_PACK_DIRS, true)) {
                $first = explode('/', $dir)[1];
                $errors[] = "database.dataDir: the directory /{$first} belongs to the container. Use a different directory, for example /var/lib/data.";
            } else {
                $out['dataDir'] = $dir;
            }
        }

        return $out;
    }

    /** An image reference with no tag and no digest, for example "ghcr.io/example/cf-golang". */
    public static function repository(string $ref): string
    {
        $ref = explode('@', $ref, 2)[0];
        $colon = strrpos($ref, ':');
        if ($colon !== false && $colon > (int) strrpos($ref, '/')) {
            $ref = substr($ref, 0, $colon);
        }

        return $ref;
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

    /** @param  list<string>  $errors */
    private static function string(object $o, string $key, string $what, array &$errors): string
    {
        if (! property_exists($o, $key)) {
            return '';
        }
        if (! is_string($o->{$key})) {
            $errors[] = "{$what}: the value must be a string.";

            return '';
        }

        return $o->{$key};
    }

    /** @param  list<string>  $errors */
    private static function text(string $key, string $s, int $min, int $max, array &$errors): void
    {
        $n = mb_strlen($s);
        if ($n < $min || $n > $max) {
            $errors[] = $min > 0 ? "{$key} needs 1 to {$max} characters." : "{$key} can have up to {$max} characters.";
        } elseif (preg_match('/\p{Cc}/u', $s) === 1) {
            $errors[] = "{$key} has a control character.";
        }
    }

    /** @param  list<string>  $errors */
    private static function command(string $key, string $s, bool $required, array &$errors): void
    {
        if ($s === '') {
            if ($required) {
                $errors[] = "{$key} is necessary.";
            }
        } elseif (! Input::valid('commandLine', $s)) {
            $errors[] = "{$key}: ".InputRules::MESSAGES['commandLine'];
        }
    }

    private static function date(string $s): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $s, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** @throws ValidationException */
    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['manifest' => $message]);
    }
}
