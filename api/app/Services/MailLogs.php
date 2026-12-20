<?php

namespace App\Services;

use App\Models\Server;
use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The search of the delivery log of the mail server (SearchMailLogs). The agent of a server
 * reads the log of its mail server from the journal of the host. Each member of a mail cluster
 * has its own journal: the panel asks each member that is not offline, in turn, and merges the
 * entries, the newest entry first.
 *
 * The cursor of the panel is base64url JSON with the cursor of the agent of each member, or
 * "end" for a member with no older entries. A member with no cursor starts at the newest entry.
 * A member that is offline or that fails gets "end": the next pages do not ask it, and
 * "partial" tells the user.
 */
class MailLogs
{
    /** The cursor of a member with no older entries. */
    public const END = 'end';

    /** The time for the answer of one server, in seconds. */
    private const TIMEOUT = 75;

    /** The time for the answer of one member of a mail cluster, in seconds. */
    private const MEMBER_TIMEOUT = 30;

    public function __construct(private AgentClient $agent) {}

    /**
     * The servers with the journal of the mail domains of a server: the members of its mail
     * cluster in the order of their names, or the server alone.
     *
     * @return Collection<int, Server>
     */
    public static function servers(Server $server): Collection
    {
        return $server->mail_cluster_id === null ? collect([$server]) : Server::where('mail_cluster_id', $server->mail_cluster_id)->orderBy('name')->get();
    }

    /**
     * Searches the delivery log of the servers, and gives the answer of the API.
     *
     * @param  Collection<int, Server>  $servers
     * @param  array<string, mixed>  $call  the request for the agent, with an empty cursor
     * @param  string  $notReady  the text when the server has no mail server
     * @return array<string, mixed>
     */
    public function search(Collection $servers, array $call, ?string $cursor, string $notReady): array
    {
        $servers = $servers->values();
        $before = self::decode((string) $cursor, $servers);
        $cluster = $servers->count() > 1;
        $answers = [];
        $failure = null;
        $missing = [];
        foreach ($servers as $server) {
            $from = $before[$server->id] ?? '';
            if ($from === self::END) {
                continue;
            }
            // The panel does not wait for a member that does not answer.
            if ($cluster && in_array($server->state, Server::DOWN, true)) {
                $missing[] = $server->id;

                continue;
            }
            $call['cursor'] = $from;
            try {
                $answers[$server->id] = $this->agent->call($server, 'SearchMailLogs', array_filter($call, fn ($v) => $v !== '' && $v !== [] && $v !== false), $cluster ? self::MEMBER_TIMEOUT : self::TIMEOUT);
            } catch (AgentCallException $e) {
                $failure ??= $e;
                $missing[] = $server->id;
            }
        }
        $partial = $missing !== [];
        // With no answer, the error is for the first page, or for a page that a member failed.
        // The members at the end of their log gave all their entries.
        if ($answers === [] && $partial && ($failure !== null || ! in_array(self::END, $before, true))) {
            $e = $failure ?? new AgentCallException('unavailable', '');
            abort($e->status(), match ($e->agentCode) {
                'unavailable' => 'The panel cannot connect to the mail server. Try again later.',
                'failed_precondition' => $notReady,
                default => $e->userMessage(),
            });
        }

        [$entries, $after, $back] = self::merge($answers, $before, (int) $call['limit']);
        foreach ($missing as $id) {
            $after[$id] = self::END;
        }
        $next = [];
        foreach ($servers as $server) {
            if (($after[$server->id] ?? '') !== '') {
                $next[$server->id] = $after[$server->id];
            }
        }
        $done = $servers->every(fn (Server $s) => ($after[$s->id] ?? '') === self::END);

        return [
            'entries' => array_map(self::entry(...), $entries),
            'next' => $done ? null : self::encode($next),
            'readBackTo' => $done ? null : $back,
            'partial' => $partial,
        ];
    }

    /**
     * Merges the pages of the members, the newest entry first, and gives the first entries
     * with the next cursor of each member and the time back to which the page has all entries.
     * Two entries with the same time keep the order of the members. A member with no entry in
     * the result keeps its cursor.
     *
     * A member with older entries read its journal back to a time (readBackTo). It can have
     * entries before that time that the other members do not know, so the page has no entry
     * before the latest of these times.
     *
     * @param  array<string, array<string, mixed>>  $answers  the answer of each member that answered
     * @param  array<string, string>  $before  the cursor of each member
     * @return array{list<array<string, mixed>>, array<string, string>, ?string}
     */
    private static function merge(array $answers, array $before, int $limit): array
    {
        $lists = $keys = $taken = [];
        $back = null;
        $stop = '';
        foreach ($answers as $id => $answer) {
            $lists[$id] = array_values(array_filter((array) ($answer['entries'] ?? []), 'is_array'));
            $keys[$id] = array_map(fn (array $e) => self::key((string) ($e['at'] ?? '')), $lists[$id]);
            $taken[$id] = 0;
            $time = (string) ($answer['readBackTo'] ?? '');
            if ((string) ($answer['next'] ?? '') !== '' && self::key($time) > $stop) {
                [$back, $stop] = [$time, self::key($time)];
            }
        }
        $entries = [];
        while (count($entries) < $limit) {
            $best = null;
            foreach ($lists as $id => $list) {
                if ($taken[$id] < count($list) && ($best === null || $keys[$id][$taken[$id]] > $keys[$best][$taken[$best]])) {
                    $best = $id;
                }
            }
            if ($best === null || $keys[$best][$taken[$best]] < $stop) {
                break;
            }
            $entries[] = $lists[$best][$taken[$best]++];
        }
        if (count($entries) === $limit && $entries !== []) {
            // The page is full: the next page starts after its last entry.
            $last = end($entries);
            if (self::key((string) ($last['at'] ?? '')) > $stop) {
                $back = (string) $last['at'];
            }
        }
        // One line of the journal can give two entries with the same cursor, and the next page
        // of the member starts after that line. So the page also takes the other entries of the
        // line, after the limit and before the stop time. These entries are older.
        $rest = [];
        foreach ($lists as $id => $list) {
            for ($n = $taken[$id]; $n > 0 && $n < count($list) && (string) ($list[$n]['cursor'] ?? '') !== '' && ($list[$n]['cursor'] ?? '') === ($list[$n - 1]['cursor'] ?? ''); $n++) {
                $rest[] = ['entry' => $list[$n], 'key' => $keys[$id][$n]];
            }
            $taken[$id] = $n;
        }
        usort($rest, fn (array $a, array $b) => $b['key'] <=> $a['key']);
        foreach ($rest as $r) {
            $entries[] = $r['entry'];
        }

        $after = $before;
        foreach ($lists as $id => $list) {
            $n = $taken[$id];
            if ($n === count($list)) {
                $next = (string) ($answers[$id]['next'] ?? '');
                $after[$id] = $next !== '' ? $next : self::END;
            } elseif ($n > 0 && (string) ($list[$n - 1]['cursor'] ?? '') !== '') {
                $after[$id] = (string) $list[$n - 1]['cursor'];
            }
        }

        return [$entries, $after, $back];
    }

    /**
     * An entry of the agent for the API. The agent leaves out each field with an empty value,
     * and gives each 64-bit number as text. The API does not show the cursor of the entry.
     *
     * @param  array<string, mixed>  $e
     * @return array<string, mixed>
     */
    private static function entry(array $e): array
    {
        $text = fn (string $key) => ($e[$key] ?? '') !== '' ? (string) $e[$key] : null;
        $number = fn (string $key) => (int) ($e[$key] ?? 0) !== 0 ? (int) $e[$key] : null;

        return [
            'at' => (string) ($e['at'] ?? ''),
            'status' => (string) ($e['status'] ?? ''),
            'event' => (string) ($e['event'] ?? ''),
            'queueId' => $text('queueId'),
            'sender' => (string) ($e['sender'] ?? ''),
            'recipients' => array_values(array_map('strval', array_filter((array) ($e['recipients'] ?? []), 'is_string'))),
            'account' => $text('account'),
            'remote' => $text('remote'),
            'code' => $number('code'),
            'detail' => (string) ($e['detail'] ?? ''),
            'size' => $number('size'),
        ];
    }

    /** A key that sorts the times of the entries. A time that is not valid comes last. */
    private static function key(string $time): string
    {
        if ($time === '') {
            return '';
        }
        try {
            return Carbon::parse($time)->utc()->format('Y-m-d\TH:i:s.u');
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * The cursor of each member in the cursor of the panel.
     *
     * @param  Collection<int, Server>  $servers
     * @return array<string, string>
     */
    private static function decode(string $cursor, Collection $servers): array
    {
        if ($cursor === '') {
            return [];
        }
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $map = $json === false ? null : json_decode($json, true);
        $ids = $servers->pluck('id')->all();
        $valid = is_array($map);
        foreach ($valid ? $map : [] as $id => $value) {
            if (! in_array((string) $id, $ids, true) || ! is_string($value) || ($value !== '' && $value !== self::END && ! Input::valid('logCursor', $value))) {
                $valid = false;
            }
        }
        if (! $valid) {
            throw ValidationException::withMessages(['cursor' => InputRules::MESSAGES['logCursor']]);
        }

        return array_combine(array_map('strval', array_keys($map)), $map);
    }

    /** @param  array<string, string>  $cursors */
    private static function encode(array $cursors): string
    {
        return rtrim(strtr(base64_encode((string) json_encode((object) $cursors, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    }
}
