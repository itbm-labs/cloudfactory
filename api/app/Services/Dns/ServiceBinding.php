<?php

namespace App\Services\Dns;

use App\Validation\Input;
use App\Validation\InputRules;
use InvalidArgumentException;

/**
 * The value of an HTTPS or SVCB record (RFC 9460): "target params". The priority (the
 * SvcPriority) is in the priority field of the record, as for MX and SRV.
 *
 * - The target is "." (the name of the record) or a full host name with no dot at the end.
 * - The priority 0 is the alias mode: the record has a target and no SvcParams.
 * - The SvcParams are mandatory, alpn, no-default-alpn, port, ipv4hint, ech and ipv6hint. Each
 *   key is in the value one time. A list has commas. The value has no quotation marks and no
 *   backslashes.
 *
 * The rule "dnsSvcb" of schema/input-rules.json checks the form. This class checks the rest,
 * as the agent does (validate.DNSServiceBinding), with the cases of
 * schema/dns-record-vectors.json. The panel keeps the SvcParams in the order of their numbers.
 */
class ServiceBinding
{
    /** The keys that the panel takes, in the order of their numbers (RFC 9460, section 14.3.2). */
    public const KEYS = ['mandatory', 'alpn', 'no-default-alpn', 'port', 'ipv4hint', 'ech', 'ipv6hint'];

    /**
     * Gives the value in the form that the panel keeps: one space between the parts, the
     * target in lower case, and the SvcParams in the order of their numbers.
     *
     * @throws InvalidArgumentException with a message for the user.
     */
    public static function normalize(int $priority, string $value): string
    {
        if (preg_match('/["\\\\]/', $value)) {
            throw new InvalidArgumentException('Do not use quotation marks or backslashes. Write a list with commas, for example alpn=h3,h2.');
        }
        $parts = preg_split('/\s+/', trim($value)) ?: [];
        $target = strtolower((string) array_shift($parts));
        $target = $target === '.' ? '.' : rtrim($target, '.');
        if ($target !== '.' && ! Input::valid('dnsHost', $target)) {
            throw new InvalidArgumentException('Start with the target: "." for the name of the record itself, or the full host name of the service, for example svc.example.net.');
        }
        if ($priority === 0 && $parts !== []) {
            throw new InvalidArgumentException('A record with the priority 0 (alias mode) has only a target. Remove the parameters, or use a priority from 1 to 65535.');
        }

        $params = [];
        foreach ($parts as $part) {
            [$key, $data] = str_contains($part, '=') ? explode('=', $part, 2) : [$part, null];
            if (! in_array($key, self::KEYS, true)) {
                throw new InvalidArgumentException("The panel does not know the parameter {$key}. Use mandatory, alpn, no-default-alpn, port, ipv4hint, ech or ipv6hint, in lower-case letters.");
            }
            if (array_key_exists($key, $params)) {
                throw new InvalidArgumentException("The parameter {$key} is in the value two times. Give each parameter one time, with a list after it if necessary.");
            }
            $params[$key] = self::data($key, $data);
        }
        if (isset($params['mandatory'])) {
            $listed = explode(',', $params['mandatory']);
            foreach ($listed as $i => $key) {
                if (! array_key_exists($key, $params)) {
                    throw new InvalidArgumentException("The parameter mandatory names {$key}, but the value has no {$key}. Add {$key}, or remove it from mandatory.");
                }
                if (array_search($key, $listed, true) !== $i) {
                    throw new InvalidArgumentException("The parameter mandatory names {$key} two times.");
                }
            }
            usort($listed, fn (string $a, string $b) => array_search($a, self::KEYS, true) <=> array_search($b, self::KEYS, true));
            $params['mandatory'] = implode(',', $listed);
        }
        if (array_key_exists('no-default-alpn', $params) && ! isset($params['alpn'])) {
            throw new InvalidArgumentException('The parameter no-default-alpn needs alpn in the same record, for example alpn=h2 no-default-alpn.');
        }

        $out = [$target];
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $params)) {
                $out[] = $params[$key] === null ? $key : "{$key}={$params[$key]}";
            }
        }
        $value = implode(' ', $out);
        if (! Input::valid('dnsSvcb', $value)) {
            throw new InvalidArgumentException(InputRules::MESSAGES['dnsSvcb']);
        }

        return $value;
    }

    /**
     * The value of one SvcParam in the form that the panel keeps, or null for no-default-alpn.
     *
     * @throws InvalidArgumentException
     */
    private static function data(string $key, ?string $data): ?string
    {
        if ($key === 'no-default-alpn') {
            if ($data !== null) {
                throw new InvalidArgumentException('The parameter no-default-alpn has no value. Write only no-default-alpn.');
            }

            return null;
        }
        if ($data === null || $data === '') {
            throw new InvalidArgumentException("Give a value after {$key}=.");
        }
        if ($key === 'mandatory' && in_array('mandatory', explode(',', $data), true)) {
            throw new InvalidArgumentException('The parameter mandatory cannot name itself.');
        }
        if ($key === 'ipv6hint') {
            $data = strtolower($data);
        }
        // The rule of the full value checks the form of one parameter after the target ".".
        $valid = Input::valid('dnsSvcb', ". {$key}={$data}")
            && ($key !== 'ipv6hint' || collect(explode(',', $data))->every(fn (string $a) => Input::valid('ipv6', $a)));
        if (! $valid) {
            throw new InvalidArgumentException(match ($key) {
                'alpn' => 'Give the protocols (ALPN IDs) with commas, for example alpn=h3,h2. An ID has lower-case letters, digits, dots, hyphens, underscores and slashes. In a list, each ID before the last ID has 2 or more characters.',
                'port' => 'Give one port from 0 to 65535, for example port=8443.',
                'ipv4hint' => 'Give IPv4 addresses with commas, for example ipv4hint=203.0.113.10,203.0.113.11.',
                'ipv6hint' => 'Give IPv6 addresses with commas, for example ipv6hint=2001:db8::10.',
                'ech' => 'Give the ECH configuration list in Base64, as your server or CDN gives it.',
                default => 'Give the other parameters that a client must know, with commas, for example mandatory=alpn,port.',
            });
        }

        return $data;
    }
}
