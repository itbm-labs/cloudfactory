<?php

namespace App\Services\Stacks;

use LogicException;

/**
 * The references of a stack file (docs/stacks.md): ${member.host} and ${member.port} in the
 * value of an environment variable. A reference gives the network name or the port of a
 * different member of the same stack. "$${" is the text "${". There is no other substitution:
 * no environment of the panel, no file and no command.
 */
final class References
{
    public const PATTERN = '/\$\{([a-z](?:[a-z0-9-]{0,38}[a-z0-9])?)\.(host|port)\}/';

    /** A reference at the position of the scan. */
    private const AT = '/\G\$\{([a-z](?:[a-z0-9-]{0,38}[a-z0-9])?)\.(host|port)\}/';

    /** A member name and a field that is not host or port. */
    private const OTHER_FIELD = '/\G\$\{[a-z](?:[a-z0-9-]{0,38}[a-z0-9])?\.[^}]*\}/';

    public const SYNTAX = 'Write $${ for the text ${. A reference has the form ${member.host} or ${member.port}.';

    public const FIELD = 'Use host or port after the name of the member, for example ${shop-db.host}.';

    /**
     * The references of a value, in order, or the error message of the first ${ that is not a
     * reference. "$${" is the text "${".
     *
     * @return array{refs: list<array{name: string, field: 'host'|'port'}>, error: ?string}
     */
    public static function scan(string $value): array
    {
        $refs = [];
        $error = self::walk($value, function (string $name, string $field) use (&$refs): void {
            $refs[] = ['name' => $name, 'field' => $field];
        }, fn () => null);

        return ['refs' => $refs, 'error' => $error];
    }

    /**
     * The value with each reference replaced. $targets has the host and the port of each
     * member, by name. "$${" becomes "${".
     *
     * @param  array<string, array{host: string, port: string}>  $targets
     */
    public static function resolve(string $value, array $targets): string
    {
        $out = '';
        $error = self::walk($value, function (string $name, string $field) use (&$out, $targets): void {
            if (! isset($targets[$name][$field])) {
                throw new LogicException("The stack has no target {$name}.");
            }
            $out .= $targets[$name][$field];
        }, function (string $text) use (&$out): void {
            $out .= $text;
        });
        if ($error !== null) {
            throw new LogicException('The value has a reference error.');
        }

        return $out;
    }

    /**
     * Reads the value from left to right. $ref gets each reference, $text each part of text.
     * The result is the error message of the first ${ that is not a reference, or null.
     *
     * @param  callable(string, string): void  $ref
     * @param  callable(string): void  $text
     */
    private static function walk(string $value, callable $ref, callable $text): ?string
    {
        $length = strlen($value);
        $i = 0;
        $start = 0;
        while ($i < $length) {
            if ($value[$i] !== '$') {
                $i++;

                continue;
            }
            if (substr($value, $i, 3) === '$${') {
                $text(substr($value, $start, $i - $start).'${');
                $i += 3;
                $start = $i;

                continue;
            }
            if (($value[$i + 1] ?? '') !== '{') {
                $i++;

                continue;
            }
            if (preg_match(self::AT, $value, $match, 0, $i) === 1) {
                $text(substr($value, $start, $i - $start));
                $ref($match[1], $match[2]);
                $i += strlen($match[0]);
                $start = $i;

                continue;
            }

            return preg_match(self::OTHER_FIELD, $value, $match, 0, $i) === 1 ? self::FIELD : self::SYNTAX;
        }
        $text(substr($value, $start));

        return null;
    }
}
