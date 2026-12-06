<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\TerminalSession;
use App\Models\Website;
use App\Services\SessionAccess;
use App\Validation\Input;
use App\Validation\InputRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The SSH sessions of the websites (docs/security.md#the-ssh-shell). sshd in the SFTP container
 * of the server checks the key. Before anything runs, the agent asks the panel to open the
 * session. The panel checks the website, adds the session and its command to the command log,
 * and gives the ID of the session. A refusal or no answer means that nothing runs. The agent
 * then reports the session to TerminalController, as for the web terminal.
 */
class SshSessionController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        /** @var Server $server */
        $server = $request->attributes->get('server');
        $data = $request->validate([
            'websiteId' => ['required', 'string', 'size:26'],
            'unixUser' => ['required', 'string', Input::rule('unixUser')],
            'mode' => ['required', 'string', Rule::in(TerminalSession::MODES)],
            // The command line that the client gave. The agent refuses a longer command, so the
            // log keeps each command in full. A shell logs its commands later, and SFTP has none.
            'command' => ['nullable', 'required_if:mode,command,exec', 'prohibited_unless:mode,command,exec', 'string', 'max:'.InputRules::MAX_SSH_COMMAND_CHARS],
            'term' => ['nullable', 'string', Input::rule('terminalType')],
            // The size of the terminal. A session with no terminal has no size.
            'cols' => ['nullable', 'integer', 'between:10,1000'],
            'rows' => ['nullable', 'integer', 'between:2,500'],
            'clientAddress' => ['nullable', 'ip'],
        ]);
        // A website of a different server, or a different user, is not found.
        $website = Website::whereKey($data['websiteId'])->where('server_id', $server->id)->where('unix_user', $data['unixUser'])->firstOrFail();
        if ($reason = SessionAccess::sshRefusal($website, $data['mode'])) {
            abort(409, $reason);
        }

        // The command is in the log before it runs.
        $session = DB::transaction(function () use ($website, $data) {
            $now = now();
            $session = $website->terminalSessions()->create([
                'kind' => TerminalSession::KIND_SSH,
                'mode' => $data['mode'],
                'customer_id' => $website->customer_id,
                // The panel does not know the person: sshd in the SFTP container logs the key.
                'actor' => 'SSH key',
                'ip' => $data['clientAddress'] ?? null,
                'state' => TerminalSession::OPEN,
                'cols' => $data['cols'] ?? 0,
                'rows' => $data['rows'] ?? 0,
                'started_at' => $now,
                'seen_at' => $now,
            ]);
            if (($data['command'] ?? '') !== '') {
                // The end of the session writes the exit code to this entry. The agent clock can
                // give a typed command an earlier time, so the first entry can be a different one.
                [$commandId] = TerminalController::addCommands($session, [['command' => $data['command'], 'at' => $now->toIso8601String()]]);
                $session->update(['website_command_id' => $commandId]);
            }

            return $session;
        });

        return response()->json(['sessionId' => $session->id], 201);
    }
}
