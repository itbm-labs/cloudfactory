<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Enums\ServerRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\Server;
use App\Models\StorageInstance;
use App\Services\Audit;
use App\Services\JobDispatcher;
use App\Services\Storage\StorageServers;
use App\Validation\Input;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Sets up storage on a server with the storage role (docs/storage.md). Only an administrator
 * does this. The agent checks the SeaweedFS image, gives the host name to the edge proxy, and
 * waits for the TLS certificate of the name.
 */
class StorageServerController extends Controller
{
    public function __construct(private JobDispatcher $jobs) {}

    public function update(Request $request, string $id): JsonResponse
    {
        $server = Server::withCount(['websites', 'databaseServers'])->findOrFail($id);
        $data = $request->validate(['hostname' => ['required', 'string', Input::rule('domain')]]);
        $hostname = strtolower($data['hostname']);
        if (! in_array(ServerRole::Storage->value, $server->roles ?? [], true)) {
            throw ValidationException::withMessages(['hostname' => 'Give the server the storage role first.']);
        }
        // The websites connect to the host name. A change would stop each website that uses
        // the storage of the server.
        if ($hostname !== $server->storage_hostname && StorageInstance::where('server_id', $server->id)->exists()) {
            throw ValidationException::withMessages(['hostname' => 'This server has storage instances. The websites use the host name, thus it cannot change.']);
        }
        StorageServers::refuseUsedHostname($server, $hostname);
        $open = AgentJob::where('server_id', $server->id)->where('action', AgentAction::SetStorageServer->value)
            ->whereIn('state', [JobState::Queued->value, JobState::Running->value])->exists();
        if ($open) {
            throw ValidationException::withMessages(['hostname' => 'The panel changes the storage of this server. Wait until it is complete.']);
        }
        $previous = ['hostname' => $server->storage_hostname, 'status' => $server->storage_status];
        $server->update(['storage_hostname' => $hostname, 'storage_status' => 'starting']);
        $job = $this->jobs->dispatch($server, AgentAction::SetStorageServer, ['hostname' => $hostname, 'previous' => $previous], "Set up storage on {$server->name}", ref: 'storage-server');
        Audit::record($request, 'Set up storage', "{$server->name} {$hostname}");

        return response()->json(['server' => ServerController::present($server), 'job' => new JobResource($job)], 202);
    }
}
