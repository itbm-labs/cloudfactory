<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountExport;
use App\Services\Audit;
use App\Services\Backups\BackupDownloads;
use App\Services\SupportSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * G18: the download of a backup (docs/account-export.md). The panel prepares an archive of one
 * snapshot of a website in the format of an account export. The user downloads it with the
 * routes of the exports (download-link), and can load it into a panel with an import.
 *
 * The archive has the environment variables of the website, as an account export. Thus a
 * download needs the scopes "exports" and "backups:read", and a plugin cannot download a
 * backup.
 */
class BackupDownloadController extends Controller
{
    use Concerns;

    public function __construct(private BackupDownloads $downloads) {}

    /**
     * The downloads of the backups of a website, the newest first. Not the downloads of the
     * customer before a transfer of the website: they have its account in the archive.
     */
    public function index(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->visibleWebsites($request)->findOrFail($websiteId);
        $exports = AccountExport::where(['website_id' => $website->id, 'customer_id' => $website->customer_id])->whereNotNull('snapshot_id')
            ->with(['customer', 'user', 'parts'])->latest()->orderByDesc('id')->get();
        $hidden = Audit::hiddenActors($exports, $request->user()->visibleCustomerIds());

        return response()->json(['data' => $exports->map(fn (AccountExport $e) => AccountExportController::present($e, $hidden[$e->id] ?? null))->values()]);
    }

    /**
     * Starts the download of a snapshot. A download only reads the backup storage, so a
     * website that moves to a different server can also start one.
     */
    public function store(Request $request, string $websiteId, string $snapshotId): JsonResponse
    {
        $user = $request->user();
        abort_if($user->isPlugin(), 403, 'A plugin cannot download a backup.');
        // Team roles: a member with a list of websites cannot download an archive.
        abort_if($user->visibleWebsiteIds() !== null, 403, 'A team member with a list of websites cannot download a backup.');
        $website = $this->visibleWebsites($request)->findOrFail($websiteId);
        $snapshot = $website->snapshots()->findOrFail($snapshotId);
        // In a support session, the staff member starts the download (Audit::actorId).
        $export = $this->downloads->start($website, $snapshot, SupportSession::staff($request) ?? $user);
        if ($export->wasRecentlyCreated) {
            Audit::record($request, 'Started backup download', "{$website->name} ".$snapshot->created_at->utc()->format('Y-m-d H:i').' UTC', $website->customer_id);
        }
        $export->load(['customer', 'user', 'parts']);

        return response()->json(AccountExportController::present($export, Audit::hiddenActors(collect([$export]), $user->visibleCustomerIds())[$export->id] ?? null), 202);
    }
}
