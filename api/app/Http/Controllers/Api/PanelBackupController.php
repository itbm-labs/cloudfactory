<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\PanelSnapshot;
use App\Services\Audit;
use App\Services\Backups\PanelBackups;
use App\Services\JobDispatcher;
use App\Services\PanelUpdates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * G05: the encrypted backups of the panel (App\Services\Backups\PanelBackups). Only an
 * administrator sees them. The panel cannot restore a backup: root runs "cf-agent panel
 * restore" on the panel server, with the recovery key.
 */
class PanelBackupController extends Controller
{
    public function __construct(private JobDispatcher $jobs) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => PanelSnapshot::latest()->limit(100)->get()->map(fn (PanelSnapshot $s) => PanelBackups::present($s)),
            'repository' => BackupController::hasTarget() ? BackupController::panelRepository() : null,
            'unavailable' => PanelBackups::unavailable(),
            'running' => PanelBackups::busy(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($reason = PanelBackups::unavailable()) {
            throw ValidationException::withMessages(['target' => $reason]);
        }
        if (PanelBackups::busy()) {
            throw ValidationException::withMessages(['target' => 'A backup of the panel is in progress. Wait until it is complete.']);
        }
        // G20: the update of the panel makes its own backup, and then stops the panel.
        if (PanelUpdates::active()) {
            throw ValidationException::withMessages(['target' => 'The panel updates itself. Wait until the update is complete.']);
        }
        $job = PanelBackups::start($this->jobs, 'manual', 'Back up the panel');
        Audit::record($request, 'Backed up the panel', BackupController::panelRepository());

        return response()->json(['job' => new JobResource($job)], 202);
    }
}
