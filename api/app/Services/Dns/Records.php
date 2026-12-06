<?php

namespace App\Services\Dns;

use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The rules for the records of a DNS zone. The panel checks each record before it saves it,
 * so that the DNS servers can always load the zone. The agent checks each record again with
 * the same rules (schema/input-rules.json).
 */
class Records
{
    /** The types with a priority. For HTTPS and SVCB, it is the SvcPriority (RFC 9460). */
    public const WITH_PRIORITY = ['MX', 'SRV', 'HTTPS', 'SVCB'];

    /** The TTL of a new record when the request gives none: one hour. */
    public const DEFAULT_TTL = 3600;

    /**
     * Checks the values of a new record, or of a change of a record, and gives them in the form
     * that the panel keeps: lower case, "@" for the zone itself, no dot at the end of a host
     * name.
     *
     * @param  array<string, mixed>  $input  "type", "name", "value", "ttl", "priority" and "proxied".
     * @param  DnsRecord|null  $editing  The record that the request changes. Its type stays.
     * @return array{name: string, type: string, ttl: int, value: string, priority: ?int, proxied: ?bool}
     *
     * @throws ValidationException
     */
    public static function check(DnsZone $zone, array $input, ?DnsRecord $editing = null): array
    {
        $record = self::normalize($zone, $input, $editing);
        self::checkPlace($zone, $record['type'], $record['name'], $record['value'], $record['priority'], $editing);

        return $record;
    }

    /**
     * Checks the values of a record with the shared input rules, and gives them in the form that
     * the panel keeps. It does not compare the record with the other records of the zone, so
     * that the zone can be a zone that is not saved yet (for example the preview of an import).
     *
     * @param  array<string, mixed>  $input  "type", "name", "value", "ttl", "priority" and "proxied".
     * @return array{name: string, type: string, ttl: int, value: string, priority: ?int, proxied: ?bool}
     *
     * @throws ValidationException
     */
    public static function normalize(DnsZone $zone, array $input, ?DnsRecord $editing = null): array
    {
        $type = $editing?->type ?? strtoupper(trim((string) ($input['type'] ?? '')));
        if (! in_array($type, InputRules::DNS_RECORD_TYPES, true)) {
            self::fail('type', 'Select one of these types: '.implode(', ', InputRules::DNS_RECORD_TYPES).'.');
        }
        // An external DNS provider can take fewer types (the manifest of its plugin).
        $provider = $zone->dns_account_id !== null ? $zone->account?->definition() : null;
        $types = $provider['types'] ?? null;
        if ($types !== null && ! in_array($type, $types, true)) {
            self::fail('type', "{$zone->account->providerName()} does not take {$type} records. Select one of these types: ".implode(', ', $types).'.');
        }
        $name = self::name($zone, (string) ($input['name'] ?? $editing?->name ?? '@'));
        self::checkName($type, $name);
        $ttl = $input['ttl'] ?? $editing?->ttl ?? self::DEFAULT_TTL;
        if (! is_int($ttl) || $ttl < InputRules::MIN_DNS_SHORT_TTL || $ttl > InputRules::MAX_DNS_TTL) {
            self::fail('ttl', 'Use a TTL from '.InputRules::MIN_DNS_SHORT_TTL.' to '.InputRules::MAX_DNS_TTL.' seconds.');
        }
        $priority = null;
        if (in_array($type, self::WITH_PRIORITY, true)) {
            $priority = $input['priority'] ?? $editing?->priority;
            if (! is_int($priority) || $priority < 0 || $priority > 65535) {
                self::fail('priority', in_array($type, ['HTTPS', 'SVCB'], true)
                    ? 'Use a priority from 0 to 65535: 0 for an alias of a different name, or 1 and more for a service. A lower number comes first.'
                    : 'Use a priority from 0 to 65535.');
            }
        }
        $value = self::value($type, (string) ($input['value'] ?? $editing?->value ?? ''), $priority);
        foreach ($provider !== null ? self::providerLimit($provider, $type, $priority, $value) : [] as $field => $message) {
            self::fail($field, $message);
        }
        // The proxy of the provider, for example Cloudflare: only for A, AAAA and CNAME records.
        $proxied = Proxy::check($zone, $type, isset($input['proxied']) ? (bool) $input['proxied'] : null, $editing);

        return ['name' => $name, 'type' => $type, 'ttl' => $ttl, 'value' => $value, 'priority' => $priority, 'proxied' => $proxied];
    }

    /**
     * The limits of an external DNS provider for the values of a record ("maxPriority" and
     * "maxValueLength" in the manifest of its plugin). "maxValueLength" is for the value in the
     * form of a zone file (ZoneFile::data). A record above them would stop each sync
     * of the zone, thus the panel refuses it when the user saves it.
     *
     * @param  array<string, mixed>  $provider  The provider in the manifest of its plugin.
     * @return array<string, string> The field and its message, or nothing.
     */
    public static function providerLimit(array $provider, string $type, ?int $priority, string $value): array
    {
        $most = $provider['maxPriority'][$type] ?? null;
        if ($most !== null && $priority !== null && $priority > $most) {
            return ['priority' => "{$provider['name']} takes a priority from 0 to {$most} for {$type} records."];
        }
        // The provider gets the value in the form of a zone file. For example, a TXT value gets
        // quotation marks, and a backslash before each quotation mark and backslash.
        $length = $provider['maxValueLength'] ?? null;
        $size = strlen(ZoneFile::data($type, $value, $priority));
        if ($length !== null && $size > $length) {
            return ['value' => "{$provider['name']} takes a value of at most {$length} characters. ".($size === strlen($value)
                ? "This value has {$size}."
                : "In the form of a zone file, this value has {$size}.")];
        }

        return [];
    }

    /**
     * The rules of some types for the name. A DS record is for a delegation: the DS record of
     * the zone itself goes to the registrar. A TLSA record has the port and the protocol in its
     * name (RFC 6698, section 3).
     */
    private static function checkName(string $type, string $name): void
    {
        if ($type === 'DS' && $name === '@') {
            self::fail('name', 'The zone itself cannot have a DS record in the zone. Give the DS record of the zone to the registrar of the domain. In the zone, a DS record has the name of a sub-domain with NS records, for example shop.');
        }
        if ($type === 'DS' && str_starts_with($name, '*')) {
            self::fail('name', 'A DS record cannot have a wildcard name. Use the name of a sub-domain with NS records, for example shop.');
        }
        if ($type === 'TLSA' && ! Input::valid('dnsTlsaName', $name)) {
            self::fail('name', InputRules::MESSAGES['dnsTlsaName']);
        }
    }

    /** The name of a record in its zone. A user can also type the full name. */
    private static function name(DnsZone $zone, string $name): string
    {
        $name = strtolower(rtrim(trim($name), '.'));
        if ($name === '' || $name === $zone->name) {
            return '@';
        }
        if (str_ends_with($name, '.'.$zone->name)) {
            $name = $zone->relative($name);
        }
        if (! Input::valid('dnsRecordName', $name)) {
            self::fail('name', InputRules::MESSAGES['dnsRecordName']);
        }
        if (strlen($zone->absolute($name)) > 253) {
            self::fail('name', 'The full name of the record has more than 253 characters.');
        }

        return $name;
    }

    /** The value of a record, checked with the rule of its type. */
    private static function value(string $type, string $value, ?int $priority): string
    {
        $value = trim($value);
        if ($value === '') {
            self::fail('value', 'Enter a value.');
        }
        if (in_array($type, ['HTTPS', 'SVCB'], true)) {
            try {
                return ServiceBinding::normalize((int) $priority, $value);
            } catch (InvalidArgumentException $e) {
                self::fail('value', $e->getMessage());
            }
        }
        [$rule, $value] = match ($type) {
            'A' => ['ipv4', $value],
            'AAAA' => ['ipv6', strtolower($value)],
            'CNAME', 'NS', 'MX' => ['dnsHost', strtolower(rtrim($value, '.'))],
            'SRV' => ['dnsSrv', strtolower(rtrim($value, '.'))],
            'CAA' => ['dnsCaa', $value],
            // The digest of a DS record in upper case, as the panel gives it (Dnssec::ds), and
            // the data of a TLSA record in lower case. Zone files often divide them into parts.
            'DS' => ['dnsDs', strtoupper(self::joinData($value))],
            'TLSA' => ['dnsTlsa', strtolower(self::joinData($value))],
            default => ['dnsTxt', $value],
        };
        if (! Input::valid($rule, $value)) {
            self::fail('value', match ($type) {
                'MX' => 'Enter the full host name of the mail server in lower-case letters, for example mail.example.com.',
                'CNAME' => 'Enter the full host name that this name points to, for example shop.example.net.',
                'NS' => 'Enter the full host name of the name server, for example ns1.example.net.',
                'DS', 'TLSA' => self::dataMessage($type, $value) ?? InputRules::MESSAGES[$rule],
                default => InputRules::MESSAGES[$rule],
            });
        }

        return $value;
    }

    /** The three numbers of a DS or TLSA value, then the hexadecimal data as one part. */
    private static function joinData(string $value): string
    {
        $parts = preg_split('/\s+/', $value) ?: [];

        return implode(' ', array_slice($parts, 0, 3)).(count($parts) > 3 ? ' '.implode('', array_slice($parts, 3)) : '');
    }

    /** A message for the usual errors in a DS or TLSA value, or null. */
    private static function dataMessage(string $type, string $value): ?string
    {
        $parts = explode(' ', $value);
        if (count($parts) !== 4 || ! ctype_xdigit($parts[3])) {
            return null;
        }
        [, $second, $third, $data] = $parts;
        $length = strlen($data);
        if ($type === 'DS') {
            return match (true) {
                $third === '1' => 'The panel does not take the digest type 1 (SHA-1), because it is not safe. Ask for a DS record with the digest type 2 (SHA-256) or 4 (SHA-384).',
                ! in_array($second, ['8', '10', '13', '14', '15', '16'], true) => "The panel does not take the algorithm {$second}. Use the algorithm 8, 10, 13, 14, 15 or 16. The older algorithms are not safe.",
                $third === '2' && $length !== 64 => "A digest of the type 2 (SHA-256) has 64 hexadecimal digits. This digest has {$length}.",
                $third === '4' && $length !== 96 => "A digest of the type 4 (SHA-384) has 96 hexadecimal digits. This digest has {$length}.",
                default => null,
            };
        }

        return match ($third) {
            '1' => $length !== 64 ? "The data of the matching type 1 (SHA-256) has 64 hexadecimal digits. This data has {$length}." : null,
            '2' => $length !== 128 ? "The data of the matching type 2 (SHA-512) has 128 hexadecimal digits. This data has {$length}." : null,
            '0' => $length % 2 !== 0 || $length > 4096 ? 'The data of the matching type 0 has an even number of hexadecimal digits, and at most 4096 digits.' : null,
            default => null,
        };
    }

    /**
     * The rules of the DNS for records with the same name: a name with a CNAME record has no
     * other record, and the zone itself has no CNAME record. The panel keeps the NS records of
     * the zone itself.
     */
    private static function checkPlace(DnsZone $zone, string $type, string $name, string $value, ?int $priority, ?DnsRecord $editing): void
    {
        if ($name === '@' && $type === 'CNAME') {
            self::fail('name', 'The zone itself cannot have a CNAME record. Use an A record or an AAAA record for @.');
        }
        if ($name === '@' && $type === 'NS') {
            self::fail('name', 'The panel keeps the name servers of the zone itself. Use a name such as "shop" to send a part of the zone to other name servers.');
        }
        $others = $zone->records()->where('name', $name)->when($editing, fn ($q) => $q->whereKeyNot($editing->id))->get();
        if ($type === 'CNAME' && $others->isNotEmpty()) {
            self::fail('name', $others->contains('type', 'CNAME')
                ? 'This name has a CNAME record already. A name can have only one.'
                : 'This name has other records. A name with a CNAME record cannot have other records.');
        }
        if ($type !== 'CNAME' && $others->contains('type', 'CNAME')) {
            self::fail('name', 'This name has a CNAME record. A name with a CNAME record cannot have other records.');
        }
        if ($type === 'DS' && ! $others->contains('type', 'NS')) {
            self::fail('name', "The zone has no NS record for {$name}. A DS record is for a sub-domain at different name servers: first add the NS records of {$name}, then its DS record.");
        }
        if ($editing && $editing->type === 'NS' && $editing->name !== $name) {
            self::checkRemove($zone, $editing, 'name');
        }
        if ($others->contains(fn (DnsRecord $r) => $r->type === $type && $r->value === $value && $r->priority === $priority)) {
            self::fail('value', 'The zone has this record already.');
        }
        if (! $editing && $zone->records()->count() >= InputRules::MAX_DNS_RECORDS_PER_ZONE) {
            self::fail('name', 'A zone can have '.InputRules::MAX_DNS_RECORDS_PER_ZONE.' records.');
        }
    }

    /**
     * Refuses to remove the last NS record of a name with DS records: a DS record is only for a
     * delegation. The user removes the DS records first.
     *
     * @throws ValidationException
     */
    public static function checkRemove(DnsZone $zone, DnsRecord $record, string $field = 'record'): void
    {
        if ($record->type !== 'NS' || $record->name === '@') {
            return;
        }
        $records = $zone->records()->where('name', $record->name)->whereKeyNot($record->id)->whereIn('type', ['DS', 'NS'])->pluck('type');
        if ($records->contains('DS') && ! $records->contains('NS')) {
            self::fail($field, "This is the last NS record of {$record->name}, and {$record->name} has DS records. Remove the DS records of {$record->name} first.");
        }
    }

    /** @throws ValidationException */
    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
