<?php

namespace App\Validation;

/**
 * Checks the php.ini values of a website. The settings, their types and their ranges are in the
 * table phpIni of schema/input-rules.json (InputRules::PHP_INI). The agent checks each value with
 * the same table (agent/internal/validate/phpini.go), and the two run the examples in
 * schema/input-vectors.json.
 *
 * The panel also refuses two values that the agent accepts: a value that is more than the
 * memory limit of the website (the agent writes the memory limit in its place), and a time zone
 * that is not in the list of PHP.
 */
final class PhpIni
{
    /** The error of one value, or null for a valid value. */
    public static function check(string $key, mixed $value, int $memoryBytes): ?string
    {
        $setting = InputRules::PHP_INI[$key] ?? null;
        if ($setting === null) {
            return "You cannot set {$key}.";
        }
        if (! is_string($value) && ! is_int($value)) {
            return 'Enter a value.';
        }
        $value = (string) $value;

        return match ($setting['type']) {
            'bool' => in_array($value, InputRules::INI_BOOLEANS, true) ? null : 'Enter On or Off.',
            'enum' => in_array($value, $setting['values'], true) ? null : 'Enter one of these values: '.implode(', ', $setting['values']).'.',
            'timezone' => Input::valid('timeZone', $value) && in_array($value, timezone_identifiers_list(), true) ? null : InputRules::MESSAGES['timeZone'],
            'int' => self::checkNumber($setting, $value, $memoryBytes),
            'size' => self::checkSize($setting, $value, $memoryBytes),
        };
    }

    /**
     * The settings for the web panel: the key, the type, the description, an example and the
     * range of each setting.
     *
     * @return list<array<string, mixed>>
     */
    public static function settings(): array
    {
        $out = [];
        foreach (InputRules::PHP_INI as $key => $setting) {
            $out[] = [
                'key' => $key,
                'type' => $setting['type'],
                'description' => $setting['description'],
                'example' => $setting['example'],
                'min' => $setting['min'] ?? null,
                'max' => $setting['max'] ?? null,
                'unit' => $setting['unit'] ?? null,
                'values' => $setting['type'] === 'bool' ? ['On', 'Off'] : ($setting['values'] ?? null),
                'memoryBound' => $setting['memoryBound'] ?? false,
            ];
        }

        return $out;
    }

    /**
     * The values that the agent writes in the php.ini file for this memory limit
     * (IniSetting.Limit in agent/internal/validate/phpini.go). A value of a setting with
     * memoryBound that is more than the memory limit gets the memory limit in its place.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, string>
     */
    public static function limited(array $values, int $memoryBytes): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            $value = (string) $value;
            $setting = InputRules::PHP_INI[$key] ?? null;
            if ($setting !== null && ($setting['memoryBound'] ?? false) && $memoryBytes > 0) {
                $megabytes = ($setting['unit'] ?? '') === 'megabytes';
                $bytes = $megabytes ? (int) $value * 1024 ** 2 : self::bytes($value);
                if ($bytes > $memoryBytes) {
                    $value = (string) max($megabytes ? intdiv($memoryBytes, 1024 ** 2) : $memoryBytes, $setting['min']);
                }
            }
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /**
     * True when a change of the memory limit changes the php.ini file of the website. Then the
     * website needs a new container with the new file (SetRuntime).
     *
     * @param  array<string, mixed>  $values
     */
    public static function memoryChangesFile(array $values, int $oldMemoryBytes, int $newMemoryBytes): bool
    {
        return $oldMemoryBytes !== $newMemoryBytes && self::limited($values, $oldMemoryBytes) !== self::limited($values, $newMemoryBytes);
    }

    /** The bytes of a size, for example 268435456 for "256M". */
    public static function bytes(string $value): int
    {
        $n = (int) $value;

        return match (strtoupper(substr($value, -1))) {
            'G' => $n * 1024 ** 3,
            'M' => $n * 1024 ** 2,
            'K' => $n * 1024,
            default => $n,
        };
    }

    /** A size for a message: "16M" for 16777216. */
    public static function size(int $bytes): string
    {
        foreach (['G' => 1024 ** 3, 'M' => 1024 ** 2, 'K' => 1024] as $suffix => $scale) {
            if ($bytes >= $scale && $bytes % $scale === 0) {
                return intdiv($bytes, $scale).$suffix;
            }
        }

        return (string) $bytes;
    }

    /** @param  array<string, mixed>  $setting */
    private static function checkNumber(array $setting, string $value, int $memoryBytes): ?string
    {
        $max = $setting['max'];
        if (($setting['memoryBound'] ?? false) && ($setting['unit'] ?? '') === 'megabytes') {
            $max = max($setting['min'], min($max, intdiv($memoryBytes, 1024 ** 2)));
        }
        if (Input::valid('iniNumber', $value) && (int) $value >= $setting['min'] && (int) $value <= $max) {
            return null;
        }
        $what = match ($setting['unit'] ?? '') {
            'seconds' => 'a number of seconds',
            'megabytes' => 'a number of megabytes',
            'bytes' => 'a number of bytes',
            default => 'a number',
        };

        return "Enter {$what} from {$setting['min']} to {$max}.";
    }

    /** @param  array<string, mixed>  $setting */
    private static function checkSize(array $setting, string $value, int $memoryBytes): ?string
    {
        if (! Input::valid('iniSize', $value)) {
            return "Enter a size, for example {$setting['example']}.";
        }
        $bytes = self::bytes($value);
        if ($bytes < $setting['min']) {
            return 'The value must be '.self::size($setting['min']).' or more.';
        }
        if (($setting['memoryBound'] ?? false) && $bytes > $memoryBytes) {
            return 'The value is more than the memory limit of the website ('.self::size($memoryBytes).').';
        }
        if ($bytes > $setting['max']) {
            return 'The value must be '.self::size($setting['max']).' or less.';
        }

        return null;
    }
}
