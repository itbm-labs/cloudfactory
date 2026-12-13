<?php

namespace App\Http\Controllers\Api;

use App\Enums\WebsiteStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\WordPressSite;
use App\Plans\PlanFeatures;
use App\Services\Audit;
use App\Services\WebsiteTransfer;
use App\Services\WordPressPublish;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * FR-205: the publish of a staging copy to its live site (App\Services\WordPressPublish).
 */
class WordPressPublishController extends Controller
{
    use WordPressAccess;

    /**
     * Publishes the WordPress site of a staging copy to its live site. The files, the uploads
     * and the database are each a choice. The changes to the live site since the copy go: the
     * database of the copy replaces the database of the live site.
     */
    public function store(Request $request, string $websiteId): JsonResponse
    {
        $copy = $this->changeable($request, $websiteId);
        $data = $request->validate([
            'files' => ['required', 'boolean'],
            'uploads' => ['sometimes', 'boolean'],
            'database' => ['required', 'boolean'],
        ]);
        $files = (bool) $data['files'];
        $uploads = (bool) ($data['uploads'] ?? false);
        $database = (bool) $data['database'];
        if (! $files && ! $database) {
            throw ValidationException::withMessages(['files' => 'Select the files, the database or both.']);
        }
        if ($uploads && ! $files) {
            throw ValidationException::withMessages(['uploads' => 'The uploads go with the files. Select the files too.']);
        }
        if (! $copy->staging_of) {
            throw ValidationException::withMessages(['website' => 'This website is not a staging copy. Only a staging copy can go to its live site.']);
        }
        // The user must be able to change the live site too.
        $live = $this->changeable($request, $copy->staging_of);
        PlanFeatures::requireFor($live, 'staging');
        $copySite = $this->ready($copy);
        // The user is on the page of the copy: the messages name the live site.
        $liveSite = $live->wordpress()->first();
        abort_if($liveSite?->status !== WordPressSite::READY, 409, "WordPress is not ready on the live site {$live->name}. Check WordPress there first.");
        abort_if($live->status !== WebsiteStatus::Running, 409, "The live site {$live->name} does not run. Start it first.");
        // The database of the copy replaces a database of the live site.
        abort_if($database && ! $request->user()->tokenCan('databases:write'), 403, 'This publish needs a token with the scope databases:write.');
        $job = DB::transaction(function () use ($copy, $live, $copySite, $liveSite, $files, $uploads, $database) {
            // A transfer can give a website a different customer (WebsiteTransfer). The locks
            // also keep a second publish to the live site out until this one has its job.
            WebsiteTransfer::refuseNewCustomer($live);
            WebsiteTransfer::refuseNewCustomer($copy);
            WordPressPublish::check($copy, $live, $copySite, $liveSite, $database);

            return WordPressPublish::start($copy, $live, $copySite, $liveSite, $files, $uploads, $database);
        });
        Audit::record($request, 'Published staging copy', "{$copy->name} → {$live->name}", $live->customer_id);

        return response()->json(['job' => new JobResource($job), 'liveWebsiteId' => $live->id], 202);
    }
}
