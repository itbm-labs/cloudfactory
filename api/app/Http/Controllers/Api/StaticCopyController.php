<?php

namespace App\Http\Controllers\Api;

use App\Enums\AgentAction;
use App\Enums\WebsiteStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\Website;
use App\Services\Audit;
use App\Services\JobDispatcher;
use App\Services\WebsiteAccess;
use App\Services\WebsiteEdge;
use App\Services\WebsiteStatic;
use App\Services\WebsiteTransfer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The static copy of a WordPress site (App\Services\WebsiteStatic). A publication makes the copy
 * in the container of the website. A change of who gets the copy goes to the edge route at once.
 * The container of the website does not restart.
 */
class StaticCopyController extends Controller
{
    use Concerns;

    public function __construct(private JobDispatcher $jobs) {}

    public function show(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);

        return response()->json(self::present($website));
    }

    public function update(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->refuseChange($request, $websiteId);
        $data = $request->validate(['serving' => ['required', 'boolean']]);
        $serving = (bool) $data['serving'];
        if (WebsiteStatic::of($website)['serving'] === $serving) {
            return response()->json([...self::present($website), 'job' => null]);
        }
        if ($serving) {
            self::requireWordPress($website);
            abort_if(WebsiteStatic::of($website)['publishedAt'] === null, 409, 'Publish the static copy first.');
            abort_if(WebsiteAccess::of($website)['panelOnly'], 409, 'Only panel users can open this website. Allow all visitors first.');
        }
        $job = DB::transaction(function () use ($website, $serving) {
            // A transfer of the website gives it a different customer and a new access key at
            // the same time (WebsiteTransfer). The change uses the edge after the lock.
            WebsiteTransfer::refuseNewCustomer($website);
            $website->refresh();
            $edge = WebsiteEdge::of($website);
            $edge['static'] = WebsiteStatic::change($website, $serving);
            // The users of the panel open WordPress with the access cookie.
            $edge['access'] = $serving ? WebsiteAccess::withKey($website) : $edge['access'];
            $website->update(['edge' => $edge]);

            // The panel adds the current value each time that it sends the job (AgentClient).
            return $this->jobs->dispatch($website->server, AgentAction::SetWebsiteEdge, [
                'websiteId' => $website->id,
                'unixUser' => $website->unix_user,
            ], $serving ? 'Serve static copy' : 'Serve WordPress', $website);
        });
        Audit::record($request, 'Changed static copy', $website->name.': '.($serving ? 'visitors get the static copy' : 'visitors get WordPress'), $website->customer_id);

        return response()->json([...self::present($website->refresh()), 'job' => new JobResource($job)], 202);
    }

    /** Makes the copy again with Staatic. The agent installs the plugin when necessary. */
    public function publish(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->refuseChange($request, $websiteId);
        self::requireWordPress($website);
        abort_if($website->status !== WebsiteStatus::Running, 409, 'The website does not run. Start it before you publish the static copy.');
        Audit::record($request, 'Published static copy', $website->name, $website->customer_id);

        return response()->json(['job' => new JobResource(WebsiteStatic::publish($website, $this->jobs))], 202);
    }

    /**
     * The website of a change, or an error when the website cannot have a static copy. A website
     * with no WordPress site can still stop the copy (requireWordPress).
     */
    private function refuseChange(Request $request, string $websiteId): Website
    {
        $website = $this->findWebsite($request, $websiteId);
        WebsiteController::refuseFailed($website);
        abort_if($website->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension first.');
        abort_unless($website->isPublic(), 409, 'Only a website with domains can have a static copy. A '.Website::KIND_NAMES[$website->kind].' gets no requests from the internet.');

        return $website;
    }

    /** A publication and the start of the copy need a WordPress site that is ready. */
    private static function requireWordPress(Website $website): void
    {
        abort_unless(WebsiteStatic::hasWordPress($website), 409, 'Only a WordPress site can have a static copy. Install WordPress first.');
    }

    /** @return array{staticCopy: array{serving: bool, publishedAt: ?string, files: ?int, destinationUrl: string}, wordpress: bool, panelOnly: bool} */
    private static function present(Website $website): array
    {
        return [
            'staticCopy' => WebsiteStatic::forApi($website),
            'wordpress' => WebsiteStatic::hasWordPress($website),
            'panelOnly' => WebsiteAccess::on($website),
        ];
    }
}
