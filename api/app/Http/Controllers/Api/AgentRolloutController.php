<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AgentRollout;
use App\Services\AgentRollouts;
use App\Services\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * G20: an administrator updates the agents of all servers to the agent version of the panel,
 * in stages (App\Services\AgentRollouts).
 */
class AgentRolloutController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(AgentRollouts::overview());
    }

    public function store(Request $request): JsonResponse
    {
        $rollout = AgentRollouts::start();
        Audit::record($request, 'Started update of the agents', $rollout->to_version);

        return response()->json(['rollout' => AgentRollouts::present($rollout)], 202);
    }

    public function pause(Request $request): JsonResponse
    {
        $rollout = AgentRollouts::pause(self::current());
        Audit::record($request, 'Paused update of the agents', $rollout->to_version);

        return response()->json(['rollout' => AgentRollouts::present($rollout)]);
    }

    public function resume(Request $request): JsonResponse
    {
        $rollout = AgentRollouts::resume(self::current());
        Audit::record($request, 'Resumed update of the agents', $rollout->to_version);

        return response()->json(['rollout' => AgentRollouts::present($rollout)]);
    }

    public function stop(Request $request): JsonResponse
    {
        $rollout = AgentRollouts::stop(self::current());
        Audit::record($request, 'Stopped update of the agents', $rollout->to_version);

        return response()->json(['rollout' => AgentRollouts::present($rollout)]);
    }

    private static function current(): AgentRollout
    {
        return AgentRollouts::current() ?? throw ValidationException::withMessages(['rollout' => 'No update of the agents is in progress.']);
    }
}
