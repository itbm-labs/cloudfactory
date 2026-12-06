<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Services\PanelUpdates;
use App\Services\ReleaseChecker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * G20: an administrator updates the panel to a new release from the panel
 * (App\Services\PanelUpdates). The panel finds the release in its registry (ReleaseChecker).
 */
class PanelUpdateController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(PanelUpdates::overview());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'max:32'],
            // True: the update starts also when the panel cannot make a backup of itself.
            'skipBackup' => ['sometimes', 'boolean'],
        ]);
        [$update, $job] = PanelUpdates::start($request, $data['version'], (bool) ($data['skipBackup'] ?? false));

        return response()->json(['update' => PanelUpdates::present($update), 'job' => new JobResource($job)], 202);
    }

    /** Checks the registry for a new release now. The scheduler also checks each day. */
    public function check(): JsonResponse
    {
        ReleaseChecker::make()->check();

        return response()->json(PanelUpdates::overview());
    }
}
