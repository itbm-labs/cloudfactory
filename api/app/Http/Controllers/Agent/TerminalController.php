<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\TerminalSession;
use App\Models\WebsiteCommand;
use App\Services\SessionAccess;
use App\Validation\InputRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The reports of the agent for the web terminal (FR-802) and for the SSH shell
 * (docs/security.md#the-ssh-shell): the commands of a session, and its end. The agent sends the
 * commands while the session is open, and a report with no commands every 30 seconds. When the
 * panel does not get them, or refuses the session, the agent closes the session.
 */
class TerminalController extends Controller
{
    /** The most commands in one report. */
    private const COMMANDS_MAX = 1000;

    /**
     * The commands of an open session. A report with no commands tells the panel that the
     * session is open. A session that the website must not have now gets 409 with the reason, and
     * the agent closes it: for example after a change of the plan, a suspension or a stop.
     */
    public function commands(Request $request, string $id): JsonResponse
    {
        $session = $this->find($request, $id);
        self::skipEmptyCommands($request);
        $data = $request->validate(self::commandRules());
        abort_if($session->state === TerminalSession::ENDED, 409, 'The session ended.');
        $session->update(['seen_at' => now()]);
        if ($reason = SessionAccess::refusal($session)) {
            abort(409, $reason);
        }
        self::addCommands($session, $data['commands']);

        return response()->json(['ok' => true]);
    }

    /** The end of a session. A second report of the same end has no effect. */
    public function end(Request $request, string $id): JsonResponse
    {
        $session = $this->find($request, $id);
        self::skipEmptyCommands($request);
        $data = $request->validate([
            ...self::commandRules(),
            'reason' => ['required', 'string', 'max:2000'],
            'exitCode' => ['nullable', 'integer', 'between:-1,255'],
            'recording' => ['nullable', 'string', 'max:'.(TerminalSession::RECORDING_MAX + 4096)],
            'recordingCut' => ['boolean'],
            'startedAt' => ['nullable', 'date'],
            'endedAt' => ['nullable', 'date'],
        ]);
        DB::transaction(function () use ($session, $data) {
            $locked = TerminalSession::whereKey($session->id)->lockForUpdate()->first();
            if (! $locked || $locked->state === TerminalSession::ENDED) {
                return;
            }
            self::addCommands($locked, $data['commands']);
            $recording = (string) ($data['recording'] ?? '');
            $locked->update([
                'state' => TerminalSession::ENDED,
                'end_reason' => Str::limit($data['reason'], 500, '…'),
                'exit_code' => $data['exitCode'] ?? null,
                'recording' => $recording === '' ? null : $recording,
                'recording_cut' => (bool) ($data['recordingCut'] ?? false),
                'started_at' => $locked->started_at ?? self::time($data['startedAt'] ?? null),
                'ended_at' => self::time($data['endedAt'] ?? null) ?? now(),
            ]);
            // The command of an SSH session with no shell gets the exit code of the session.
            if ($locked->website_command_id !== null) {
                $locked->commands()->whereKey($locked->website_command_id)->update(['exit_code' => $locked->exit_code, 'finished_at' => $locked->ended_at]);
            }
        });

        return response()->json(['ok' => true]);
    }

    /** A session of a website on the server of the agent. */
    private function find(Request $request, string $id): TerminalSession
    {
        /** @var Server $server */
        $server = $request->attributes->get('server');

        return TerminalSession::whereKey($id)->whereHas('website', fn ($q) => $q->where('server_id', $server->id))->firstOrFail();
    }

    /**
     * Removes the commands that are empty after the trim from the report. The panel trims each
     * string of a request, and an empty string becomes null. The agent does not trim some
     * characters that the panel trims, for example U+2800 and U+3164, so it can report a
     * command that is empty here. Such a command has nothing for the log. The validation would
     * refuse the full report, and the agent would lose the other commands of the report.
     */
    private static function skipEmptyCommands(Request $request): void
    {
        $commands = $request->input('commands');
        if (! is_array($commands)) {
            return;
        }
        $empty = fn (mixed $c) => is_array($c) && array_key_exists('command', $c) && ($c['command'] === null || (is_string($c['command']) && Str::trim($c['command']) === ''));
        $request->merge(['commands' => array_values(array_filter($commands, fn (mixed $c) => ! $empty($c)))]);
    }

    /** @return array<string, list<string>> */
    private static function commandRules(): array
    {
        return [
            'commands' => ['present', 'array', 'max:'.self::COMMANDS_MAX],
            'commands.*.command' => ['required', 'string', 'max:'.InputRules::MAX_SSH_COMMAND_CHARS],
            'commands.*.at' => ['required', 'date'],
        ];
    }

    /**
     * Adds commands to the command log of the website, with the person of the session. The log
     * keeps an SSH command in full, and cuts a command of the web terminal. Gives the IDs of
     * the new entries, in the order of the commands.
     *
     * @param  list<array{command: string, at: string}>  $commands
     * @return list<string>
     */
    public static function addCommands(TerminalSession $session, array $commands): array
    {
        if ($commands === []) {
            return [];
        }
        $now = now();
        [$source, $max] = $session->isSsh()
            ? [WebsiteCommand::SOURCE_SSH, InputRules::MAX_SSH_COMMAND_CHARS]
            : [WebsiteCommand::SOURCE_TERMINAL, WebsiteCommand::TERMINAL_COMMAND_MAX];
        $rows = [];
        foreach ($commands as $c) {
            $at = self::time($c['at']) ?? $now;
            // The time of the agent, but not later than the panel time: the log stays in order.
            $at = $at->gt($now) ? $now : $at;
            $rows[] = [
                // The ID has the time of the command, so the log stays in order.
                'id' => strtolower((string) Str::ulid($at)),
                'website_id' => $session->website_id,
                'customer_id' => $session->customer_id,
                'user_id' => $session->user_id,
                'actor' => $session->actor,
                'ip' => $session->ip,
                'source' => $source,
                'terminal_session_id' => $session->id,
                'command' => mb_substr($c['command'], 0, $max),
                'state' => WebsiteCommand::DONE,
                'timed_out' => false,
                'started_at' => $at,
                'finished_at' => $at,
                'created_at' => $at,
                'updated_at' => $now,
            ];
        }
        WebsiteCommand::insert($rows);
        $session->increment('command_count', count($rows));

        return array_column($rows, 'id');
    }

    private static function time(?string $value): ?Carbon
    {
        return $value === null ? null : Carbon::parse($value);
    }
}
