<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\ServerRecovery;
use App\Services\Audit;
use App\Services\ServerRecoveries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * G04: an administrator recovers a lost server onto different servers. The panel makes its
 * websites, database servers and mail domains again from the newest backups, and its storage
 * instances with empty buckets.
 */
class ServerRecoveryController extends Controller
{
    public function __construct(private ServerRecoveries $recoveries) {}

    /** The parts of the server that a recovery makes again, and the recovery when it started. */
    public function show(string $id): JsonResponse
    {
        $server = Server::findOrFail($id);
        $recovery = ServerRecovery::where('server_id', $server->id)->first();

        return response()->json([
            'plan' => $recovery ? null : ServerRecoveries::plan($server),
            'recovery' => $recovery ? self::present($recovery) : null,
        ]);
    }

    /**
     * Starts the recovery. The answer has the new password of each mailbox. The panel shows
     * the passwords one time only.
     */
    public function store(Request $request, string $id): JsonResponse
    {
        $server = Server::findOrFail($id);
        $data = $request->validate([
            'serverId' => ['sometimes', 'nullable', 'string', 'max:26'],
            'mailServerId' => ['sometimes', 'nullable', 'string', 'max:26'],
            'storageServerId' => ['sometimes', 'nullable', 'string', 'max:26'],
        ]);
        // The recovery checks only the servers that it needs (ServerRecoveries::check).
        $find = fn (string $key) => isset($data[$key]) ? Server::find($data[$key]) : null;
        $result = $this->recoveries->start($server, $find('serverId'), $find('mailServerId'), $find('storageServerId'), $request->user());
        $r = $result['recovery'];
        Audit::record($request, 'Started recovery of lost server', implode(', ', array_filter([
            $server->name.($r->target ? " to {$r->target->name}" : ''),
            $r->mailServer ? "mail to {$r->mailServer->name}" : null,
            $r->storageServer ? "storage to {$r->storageServer->name}" : null,
        ])));

        return response()->json([
            'recovery' => self::present($result['recovery']),
            'mailboxPasswords' => $result['passwords'],
        ], 202);
    }

    /** Sends again the jobs of the step that failed. */
    public function retry(Request $request, string $id): JsonResponse
    {
        $recovery = ServerRecovery::where('server_id', $id)->firstOrFail();
        $recovery = $this->recoveries->retry($recovery);
        Audit::record($request, 'Retried recovery of lost server', $recovery->server_name);

        return response()->json(['recovery' => self::present($recovery)], 202);
    }

    /** @return array<string, mixed> */
    public static function present(ServerRecovery $r): array
    {
        $plan = $r->plan ?? [];

        return [
            'id' => $r->id,
            'serverId' => $r->server_id,
            'serverName' => $r->server_name,
            'targetServerId' => $r->target_server_id,
            'targetServerName' => $r->target?->name,
            'mailServerId' => $r->mail_server_id,
            'mailServerName' => $r->mailServer?->name,
            'storageServerId' => $r->storage_server_id,
            'storageServerName' => $r->storageServer?->name,
            'state' => $r->state,
            'step' => $r->step,
            'steps' => ServerRecoveries::STEPS,
            'error' => $r->error,
            'notes' => $r->notes ?? [],
            'websites' => count($plan['websites'] ?? []),
            'databaseServers' => count($plan['databaseServers'] ?? []),
            'mailDomains' => count($plan['mailDomains'] ?? []),
            'mailboxes' => count($plan['mailboxes'] ?? []),
            'storageInstances' => count($plan['storageInstances'] ?? []),
            'createdAt' => $r->created_at?->toIso8601String(),
            'finishedAt' => $r->finished_at?->toIso8601String(),
        ];
    }
}
