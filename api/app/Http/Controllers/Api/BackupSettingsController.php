<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Services\Audit;
use App\Services\Backups\BackupSchedule;
use App\Validation\Input;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * G18: the backup settings of a website: the paths that its backups leave out, and its
 * scheduled backups on or off. The plan sets the number of backups each day.
 */
class BackupSettingsController extends Controller
{
    use Concerns;

    public function show(Request $request, string $websiteId): JsonResponse
    {
        return response()->json(BackupSchedule::present($this->findWebsite($request, $websiteId)));
    }

    public function update(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'excludes' => ['sometimes', 'array', 'max:'.BackupSchedule::MAX_EXCLUDES],
            // A path in the website, as the path of a restore of one file. To make no backup
            // of the website, turn off its backups.
            'excludes.*' => ['string', 'distinct', 'not_in:/', Input::rule('restorePath')],
        ], ['excludes.*.not_in' => 'To make no backup of the website, turn off its backups.']);
        // An administrator or a reseller turns off the backups of a website. The owner of the
        // website cannot (the owner can still make a backup).
        if (array_key_exists('enabled', $data) && (bool) $data['enabled'] !== ($website->backups_enabled ?? true)
            && ! in_array($request->user()->role, [Role::Administrator, Role::Reseller], true)) {
            abort(403, 'Only an administrator or a reseller can turn the scheduled backups of a website on or off.');
        }
        $website->update([
            ...(array_key_exists('enabled', $data) ? ['backups_enabled' => (bool) $data['enabled']] : []),
            ...(array_key_exists('excludes', $data) ? ['backup_excludes' => array_values($data['excludes']) ?: null] : []),
        ]);
        Audit::record($request, 'Changed backup settings', $website->name, $website->customer_id);

        return response()->json(BackupSchedule::present($website));
    }
}
