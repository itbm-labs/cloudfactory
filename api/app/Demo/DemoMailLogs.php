<?php

namespace App\Demo;

use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\Server;
use App\Services\AgentCallException;
use Illuminate\Support\Carbon;

/**
 * The delivery log of the demonstration mode. A real agent reads the log of the mail server
 * from the journal of the host (SearchMailLogs). The demo agent makes sample messages for the
 * mail domains of the server for the last two days, and searches them as the agent does. The
 * messages of a mail domain in a period of ten minutes are the same for each request, so that
 * "Load older entries" gives the next entries. The answers have the form of the JSON of a real
 * agent: no field with an empty value, and each 64-bit number as text.
 */
class DemoMailLogs
{
    /** The period of the sample entries. */
    private const HOURS = 48;

    /** The messages of one period of the same seed. */
    private const SLOT_SECONDS = 600;

    private const MAX_TERMS = 20;

    /** The mail domains of other mail servers, with their weights. */
    private const REMOTE_DOMAINS = [
        'gmail.example.com' => 8,
        'outlook.example.com' => 6,
        'partner.example.net' => 5,
        'mailbox.example.net' => 3,
        'reseller.example.org' => 2,
        'newsletter.example.com' => 2,
    ];

    /** The local parts of the people at other mail servers. */
    private const REMOTE_PEOPLE = [
        'morgan' => 4,
        'priya.shah' => 3,
        'tom.hughes' => 3,
        'accounts' => 2,
        'orders' => 2,
        'noreply' => 2,
    ];

    /** The IP addresses of other mail servers that send mail to this mail server. */
    private const SENDING_SERVERS = [
        '203.0.113.25' => 5,
        '198.51.100.14' => 4,
        '192.0.2.77' => 3,
        '2001:db8:5::25' => 2,
    ];

    /** The IP addresses of the customers that send mail from their mailboxes. */
    private const CLIENTS = [
        '203.0.113.7' => 5,
        '192.0.2.44' => 3,
        '2001:db8:4e::7a' => 2,
    ];

    /** The kinds of the sample messages, with their weights. */
    private const KINDS = [
        'in' => 10,
        'out' => 8,
        'local' => 2,
        'neighbour' => 1,
        'spam' => 2,
        'unknown' => 1,
        'bounce' => 1,
        'later' => 1,
    ];

    /**
     * @param  array<string, mixed>  $p  the SearchMailLogs request
     * @return array<string, mixed>
     */
    public static function search(Server $server, array $p): array
    {
        $domains = ($p['allDomains'] ?? false) ? null : array_map('strtolower', (array) ($p['domains'] ?? []));
        if ($domains === []) {
            throw new AgentCallException('invalid_argument', 'give the mail domains of the search, or all domains');
        }
        $address = strtolower((string) ($p['address'] ?? ''));
        $statuses = (array) ($p['statuses'] ?? []);
        [$include, $exclude] = self::terms((string) ($p['text'] ?? ''));
        $from = isset($p['from']) ? self::micro(Carbon::parse($p['from'])) : null;
        $to = isset($p['to']) ? self::micro(Carbon::parse($p['to'])) : null;

        $found = [];
        foreach (self::entries($server) as $e) {
            $e = $domains === null ? $e : self::visible($e, $domains);
            if ($e === null || ($from !== null && $e['at'] < $from) || ($to !== null && $e['at'] >= $to) || ($statuses !== [] && ! in_array($e['status'], $statuses, true))) {
                continue;
            }
            if ($address !== '' && $e['sender'] !== $address && $e['account'] !== $address && ! in_array($address, $e['recipients'], true)) {
                continue;
            }
            $haystack = mb_strtolower(implode(' ', [$e['status'], $e['event'], $e['queueId'], $e['sender'], ...$e['recipients'], $e['account'], $e['remote'], $e['code'] ?: '', $e['detail']]));
            foreach ($include as $w) {
                if (! str_contains($haystack, $w)) {
                    continue 2;
                }
            }
            foreach ($exclude as $w) {
                if (str_contains($haystack, $w)) {
                    continue 2;
                }
            }
            $found[] = $e;
        }

        $offset = self::offset((string) ($p['cursor'] ?? ''));
        $limit = (int) ($p['limit'] ?? 0) ?: 100;
        $page = array_slice($found, $offset, $limit);
        $answer = ['entries' => array_map(fn (array $e, int $i) => self::answer($e, $offset + $i + 1), $page, array_keys($page))];
        if ($offset + $limit < count($found)) {
            $answer['next'] = self::cursor($offset + $limit);
            // The demo agent read the log back to the last entry of the page.
            $answer['readBackTo'] = self::time(end($page)['at']);
        }

        return $answer;
    }

    /**
     * The sample entries of the mail domains of the server, the newest first. Each mail domain
     * and each period has its own seed.
     *
     * @return list<array<string, mixed>>
     */
    private static function entries(Server $server): array
    {
        $domains = MailDomain::where('server_id', $server->id)->orderBy('name')->get();
        $boxes = Mailbox::whereIn('mail_domain_id', $domains->pluck('id'))->orderBy('local_part')->get()->groupBy('mail_domain_id');
        $addresses = [];
        foreach ($domains as $domain) {
            $addresses[$domain->name] = ($boxes[$domain->id] ?? collect())->map(fn (Mailbox $m) => "{$m->local_part}@{$domain->name}")->all();
        }
        $relay = $server->mail_settings['relay']['host'] ?? null;
        $now = self::micro(Carbon::now());
        $first = intdiv($now, 1_000_000 * self::SLOT_SECONDS) * self::SLOT_SECONDS;
        $entries = [];
        foreach ($addresses as $name => $local) {
            if ($local === []) {
                continue;
            }
            // The first mailbox of each other mail domain of the mail server.
            $neighbours = array_values(array_map(fn (array $a) => $a[0], array_filter(array_diff_key($addresses, [$name => true]))));
            $busy = min(4, 1 + intdiv(count($local), 3));
            for ($slot = $first; $slot * 1_000_000 > $now - self::HOURS * 3600 * 1_000_000; $slot -= self::SLOT_SECONDS) {
                mt_srand(crc32($name.':'.$slot));
                $hour = (int) gmdate('G', $slot);
                $count = mt_rand(0, 1) + ($hour >= 7 && $hour <= 21 ? mt_rand(0, $busy) : 0);
                for ($i = 0; $i < $count; $i++) {
                    $at = ($slot + mt_rand(0, self::SLOT_SECONDS - 1)) * 1_000_000 + mt_rand(0, 999_999);
                    foreach (self::message($name, $local, $neighbours, $relay, $at) as $e) {
                        if ($e['at'] <= $now) {
                            $entries[] = $e;
                        }
                    }
                }
            }
        }
        mt_srand();
        usort($entries, fn (array $a, array $b) => $b['at'] <=> $a['at']);

        return $entries;
    }

    /**
     * The steps of one sample message of a mail domain.
     *
     * @param  list<string>  $local  the mailboxes of the mail domain
     * @param  list<string>  $neighbours  mailboxes of the other mail domains of the mail server
     * @return list<array<string, mixed>>
     */
    private static function message(string $domain, array $local, array $neighbours, ?string $relay, int $at): array
    {
        $box = $local[mt_rand(0, count($local) - 1)];
        $remoteDomain = self::pick(self::REMOTE_DOMAINS);
        $person = self::pick(self::REMOTE_PEOPLE).'@'.$remoteDomain;
        $queue = self::queueId();
        $size = mt_rand(0, 9) === 0 ? mt_rand(400_000, 4_000_000) : mt_rand(2_000, 60_000);
        $later = fn (int $minMs, int $maxMs) => $at + mt_rand($minMs, $maxMs) * 1000;
        $mx = $relay ?? 'mx.'.$remoteDomain;
        $kind = self::pick(self::KINDS);
        if ($kind === 'neighbour' && $neighbours === []) {
            $kind = 'out';
        }
        // A message from a mailbox: the customer signs in and sends it.
        $submitted = fn (array $recipients) => self::entry($at, 'accepted', 'queue.authenticated-message-queued', [
            'queueId' => $queue, 'sender' => $box, 'recipients' => $recipients, 'account' => $box, 'remote' => self::pick(self::CLIENTS),
            'detail' => 'Queued message submission for delivery', 'size' => $size,
        ]);
        $ingested = fn (int $time, string $sender, array $recipients, bool $junk = false) => self::entry($time, $junk ? 'junk' : 'delivered', $junk ? 'message-ingest.spam' : 'message-ingest.ham', [
            'queueId' => $queue, 'sender' => $sender, 'recipients' => $recipients, 'detail' => $junk ? 'Possible spam message ingested' : 'Message ingested', 'size' => $size,
        ]);
        $delivered = fn (int $time, array $recipients) => self::entry($time, 'delivered', 'delivery.delivered', [
            'queueId' => $queue, 'sender' => $box, 'recipients' => $recipients, 'remote' => $mx, 'code' => 250,
            'detail' => '250 2.0.0 Ok: queued as '.strtoupper(dechex(mt_rand(0x10000, 0xFFFFF))), 'size' => $size,
        ]);

        switch ($kind) {
            case 'in':
                return [
                    self::entry($at, 'accepted', 'queue.message-queued', [
                        'queueId' => $queue, 'sender' => $person, 'recipients' => [$box], 'remote' => self::pick(self::SENDING_SERVERS), 'detail' => 'Queued message for delivery', 'size' => $size,
                    ]),
                    $ingested($later(80, 900), $person, [$box], mt_rand(0, 6) === 0),
                ];
            case 'out':
                $recipients = mt_rand(0, 3) === 0 ? array_values(array_unique([$person, self::pick(['accounts' => 1, 'morgan' => 1]).'@partner.example.net'])) : [$person];

                return [$submitted($recipients), $delivered($later(300, 3000), $recipients)];
            case 'local':
            case 'neighbour':
                $others = array_values(array_diff($local, [$box]));
                $to = $kind === 'neighbour' ? $neighbours[mt_rand(0, count($neighbours) - 1)] : ($others === [] ? $box : $others[mt_rand(0, count($others) - 1)]);

                return [$submitted([$to]), $ingested($later(50, 400), $box, [$to])];
            case 'spam':
                return [self::entry($at, 'refused', 'spam.classify', [
                    'sender' => 'deals@offers.example.net', 'recipients' => [$box], 'remote' => '198.51.100.250', 'code' => 550, 'detail' => 'Message rejected due to excessive spam score.',
                ])];
            case 'unknown':
                return [self::entry($at, 'refused', 'smtp.mailbox-does-not-exist', [
                    'sender' => $person, 'recipients' => [self::pick(['webmaster' => 2, 'enquiries' => 1]).'@'.$domain], 'remote' => self::pick(self::SENDING_SERVERS), 'code' => 550, 'detail' => 'Mailbox does not exist',
                ])];
            case 'bounce':
                $noMx = mt_rand(0, 1) === 0;
                $recipient = $noMx ? 'info@gmial.example.com' : 'old.contact@'.$remoteDomain;
                $bounce = self::queueId();
                $notice = ['queueId' => $bounce, 'sender' => '', 'recipients' => [$box], 'size' => mt_rand(3_000, 6_000)];

                return [
                    $submitted([$recipient]),
                    self::entry($later(1000, 3000), 'bounced', 'delivery.dsn-perm-fail', $noMx
                        ? ['queueId' => $queue, 'sender' => $box, 'recipients' => [$recipient], 'detail' => 'DNS lookup failed: no MX record found.', 'size' => $size]
                        : ['queueId' => $queue, 'sender' => $box, 'recipients' => [$recipient], 'remote' => $mx, 'code' => 550, 'detail' => '550 5.1.1 Recipient address rejected: User unknown', 'size' => $size]),
                    self::entry($later(3100, 3500), 'accepted', 'queue.autogenerated-queued', $notice + ['detail' => 'Queued system generated message']),
                    self::entry($later(3600, 4000), 'delivered', 'message-ingest.ham', $notice + ['detail' => 'Message ingested']),
                ];
            default:
                // The other mail server is busy: the mail server tries again some minutes later.
                return [
                    $submitted([$person]),
                    self::entry($later(1000, 3000), 'deferred', 'delivery.dsn-temp-fail', [
                        'queueId' => $queue, 'sender' => $box, 'recipients' => [$person], 'remote' => $mx, 'code' => 451, 'detail' => '451 4.7.1 Try again later', 'size' => $size,
                    ]),
                    $delivered($later(300_000, 1_200_000), [$person]),
                ];
        }
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function entry(int $at, string $status, string $event, array $fields): array
    {
        return ['at' => $at, 'status' => $status, 'event' => $event] + $fields + [
            'queueId' => '', 'sender' => '', 'recipients' => [], 'account' => '', 'remote' => '', 'code' => 0, 'detail' => '', 'size' => 0,
        ];
    }

    /**
     * The entry that a user with these mail domains sees, as the agent gives it, or null. A
     * message from a mailbox of the domains has all its recipients. A message from a different
     * sender has only the recipients in the domains. An entry has no mailbox and client of a
     * different customer. The sample messages have no forwarders.
     *
     * @param  array<string, mixed>  $e
     * @param  list<string>  $domains
     * @return array<string, mixed>|null
     */
    private static function visible(array $e, array $domains): ?array
    {
        $in = fn (string $address) => str_contains($address, '@') && in_array(strtolower(substr($address, strrpos($address, '@') + 1)), $domains, true);
        if ($in($e['sender']) || $in($e['account'])) {
            if ($e['account'] !== '' && ! $in($e['account'])) {
                $e['account'] = $e['remote'] = '';
            }

            return $e;
        }
        $recipients = array_values(array_filter($e['recipients'], $in));
        if ($recipients === []) {
            return null;
        }
        if ($e['account'] !== '') {
            $e['account'] = $e['remote'] = '';
        }
        $e['recipients'] = $recipients;

        return $e;
    }

    /**
     * An entry in the form of the agent, with the cursor for the entries after it.
     *
     * @param  array<string, mixed>  $e
     * @return array<string, mixed>
     */
    private static function answer(array $e, int $position): array
    {
        $e['at'] = self::time($e['at']);
        $e['size'] = $e['size'] > 0 ? (string) $e['size'] : '';
        $e['cursor'] = self::cursor($position);

        return array_filter($e, fn ($v) => $v !== '' && $v !== 0 && $v !== []);
    }

    /** A queue ID of the mail server: a large number. */
    private static function queueId(): string
    {
        return '34'.sprintf('%08d%08d', mt_rand(0, 99_999_999), mt_rand(0, 99_999_999));
    }

    /**
     * A value with a weight, from the seed of the period.
     *
     * @param  array<string, int>  $weights
     */
    private static function pick(array $weights): string
    {
        $n = mt_rand(1, array_sum($weights));
        foreach ($weights as $value => $weight) {
            if (($n -= $weight) <= 0) {
                return (string) $value;
            }
        }

        return (string) array_key_last($weights);
    }

    /** A time in microseconds since 1970. */
    private static function micro(Carbon $time): int
    {
        return $time->getTimestamp() * 1_000_000 + (int) $time->format('u');
    }

    /** A time in microseconds, in the form of the agent. */
    private static function time(int $micro): string
    {
        return gmdate('Y-m-d\TH:i:s', intdiv($micro, 1_000_000)).sprintf('.%06dZ', $micro % 1_000_000);
    }

    /**
     * The words of a search, as the agent reads them: a phrase in quotes is one word, and a
     * word that starts with "-" must not be in the entry.
     *
     * @return array{list<string>, list<string>}
     */
    private static function terms(string $s): array
    {
        $include = $exclude = [];
        $s = mb_strtolower($s);
        while ($s !== '' && count($include) + count($exclude) < self::MAX_TERMS) {
            $s = ltrim($s, ' ');
            if ($s === '') {
                break;
            }
            $not = strlen($s) > 1 && $s[0] === '-' && $s[1] !== ' ';
            if ($not) {
                $s = substr($s, 1);
            }
            if ($s[0] === '"') {
                $end = strpos($s, '"', 1);
                [$word, $s] = $end === false ? [substr($s, 1), ''] : [substr($s, 1, $end - 1), substr($s, $end + 1)];
            } else {
                $end = strpos($s, ' ');
                [$word, $s] = $end === false ? [$s, ''] : [substr($s, 0, $end), substr($s, $end)];
            }
            if ($word !== '') {
                $not ? $exclude[] = $word : $include[] = $word;
            }
        }

        return [$include, $exclude];
    }

    /** The cursor of the demo agent for the entries after a position. */
    private static function cursor(int $offset): string
    {
        return rtrim(strtr(base64_encode((string) json_encode(['demo' => $offset])), '+/', '-_'), '=');
    }

    /** The position of the cursor of the demo agent. */
    private static function offset(string $cursor): int
    {
        if ($cursor === '') {
            return 0;
        }
        $data = json_decode((string) base64_decode(strtr($cursor, '-_', '+/')), true);

        return is_array($data) ? max(0, (int) ($data['demo'] ?? 0)) : 0;
    }
}
