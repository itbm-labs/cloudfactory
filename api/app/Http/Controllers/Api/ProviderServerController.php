<?php

namespace App\Http\Controllers\Api;

use App\Enums\ServerRole;
use App\Http\Controllers\Controller;
use App\Models\ProviderServer;
use App\Services\ServerProviders\ProviderServers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The servers that the panel creates at cloud providers (docs/plugins.md#server-providers).
 * Only administrators. The answers never have the join token or the user data.
 */
class ProviderServerController extends Controller
{
    public function __construct(private ProviderServers $servers) {}

    /** All servers that the panel made at a provider, the newest first, in each state. */
    public function index(): JsonResponse
    {
        $rows = ProviderServer::with(['account.plugin', 'joinToken'])->orderByDesc('created_at')->orderByDesc('id')->get();

        return response()->json(['data' => $rows->map(fn (ProviderServer $p) => ProviderServers::present($p))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        AuthController::refusePlugin($request);
        $data = $request->validate([
            'accountId' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'regex:/^[a-z][a-z0-9-]{1,30}$/'],
            'location' => ['required', 'string', 'max:100'],
            'serverType' => ['required', 'string', 'max:100'],
            'image' => ['required', 'string', 'max:100'],
            'roles' => ['sometimes', 'array', 'min:1'],
            'roles.*' => ['distinct', Rule::enum(ServerRole::class)],
            'serverGroupId' => ['sometimes', 'nullable', 'string', 'exists:server_groups,id'],
            'sshKeys' => ['sometimes', 'array', 'max:10'],
            'sshKeys.*' => ['string', 'distinct', 'max:100'],
        ], [
            'name.regex' => 'Start the name with a lower-case letter. Use lower-case letters, digits and "-", 2 to 31 characters.',
        ]);

        return response()->json(ProviderServers::present($this->servers->create($request, $data)), 201);
    }

    /** Removes a server that did not join. "atProvider=1" also deletes it at the provider. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        AuthController::refusePlugin($request);
        $row = ProviderServer::with('account.plugin')->findOrFail($id);
        $this->servers->discard($request, $row, $request->boolean('atProvider'));

        return response()->json(null, 204);
    }
}
