<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Services\Audit;
use App\Services\WordPressTools;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The WordPress tools (App\Services\WordPressTools): install, activate and delete plugins and
 * themes, the users and their passwords, and the one-time sign-in links to wp-admin. Each
 * change is a job that runs WP-CLI in the container of the website.
 */
class WordPressToolsController extends Controller
{
    use WordPressAccess;

    /**
     * Installs a plugin or a theme from WordPress.org or from the https address of a ZIP file.
     * The route gives $kind: "plugin" or "theme".
     */
    public function install(Request $request, string $websiteId, string $kind): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        $site = $this->ready($website);
        $data = $request->validate(WordPressTools::installRules());
        $this->refuseBusy($website);
        $job = WordPressTools::install($site, $kind, $data['source'], (bool) ($data['activate'] ?? false), Audit::actorId($request));
        Audit::record($request, "Installed WordPress {$kind}", "{$website->name}: {$data['source']}", $website->customer_id);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    /** Activates or deactivates a plugin, or activates a theme. */
    public function update(Request $request, string $websiteId, string $name, string $kind): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        $site = $this->ready($website);
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $this->refuseBusy($website);
        $job = WordPressTools::setActive($site, $kind, $name, (bool) $data['active'], Audit::actorId($request));
        Audit::record($request, ($data['active'] ? 'Activated' : 'Deactivated')." WordPress {$kind}", "{$website->name}: {$name}", $website->customer_id);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    /** Deletes a plugin or a theme. A plugin runs its uninstall code first. */
    public function destroy(Request $request, string $websiteId, string $name, string $kind): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        $site = $this->ready($website);
        $this->refuseBusy($website);
        $job = WordPressTools::delete($site, $kind, $name, Audit::actorId($request));
        Audit::record($request, "Deleted WordPress {$kind}", "{$website->name}: {$name}", $website->customer_id);

        return response()->json(['job' => new JobResource($job)], 202);
    }

    /** The users of the site from the last check, in the order of their IDs. */
    public function users(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        $site = $website->wordpress()->firstOrFail();

        return response()->json(['data' => $site->users ?? [], 'checkedAt' => $site->users === null ? null : $site->checked_at?->toIso8601String()]);
    }

    /** Gives a user a new password. The answer has the password, one time. */
    public function password(Request $request, string $websiteId, string $userId): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        $site = $this->ready($website);
        $this->refuseBusy($website);
        [$job, $password] = WordPressTools::setPassword($site, (int) $userId, Audit::actorId($request));
        Audit::record($request, 'Set WordPress password', "{$website->name}: user {$userId}", $website->customer_id);

        return response()->json(['password' => $password, 'job' => new JobResource($job)], 202);
    }

    /**
     * Makes a one-time sign-in link to wp-admin. The link works when the job is complete, one
     * time, for 5 minutes. A sign-in link does not wait for other WordPress jobs: the agent
     * runs the jobs of a website one after the other, and the 5 minutes start when the agent
     * writes the link.
     */
    public function signIn(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        $site = $this->ready($website);
        $data = $request->validate(['userId' => ['sometimes', 'nullable', 'integer', 'min:1']]);
        $link = WordPressTools::signIn($site, isset($data['userId']) ? (int) $data['userId'] : null);
        Audit::record($request, 'Made WordPress sign-in link', "{$website->name}: {$link['user']['login']}", $website->customer_id);

        return response()->json([
            'url' => $link['url'],
            'expiresInSeconds' => $link['expiresInSeconds'],
            'user' => $link['user'],
            'job' => new JobResource($link['job']),
        ], 202);
    }
}
