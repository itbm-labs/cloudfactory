<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\AgentJob;
use App\Models\Website;
use App\Services\Audit;
use App\Services\Storage\StorageWebsites;
use App\Validation\Input;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The storage of a website (docs/storage.md#website-storage): a bucket and a key with a write
 * grant for it. The website gets the key in its environment variables while the key is active.
 * The routes have the access rules of the website and the scope websites. A change also needs
 * the scope storage, because it makes or removes a bucket and a key of the customer. The jobs
 * of the bucket and of the key are jobs of the storage instance.
 */
class WebsiteStorageController extends Controller
{
    use Concerns;

    public function show(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);

        return response()->json(['storage' => StorageWebsites::present($website)]);
    }

    /**
     * Turns on the storage of the website, with a bucket of the customer that no website uses
     * (bucketId), or with a new bucket.
     */
    public function store(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        $data = $request->validate([
            'bucketId' => ['nullable', 'string', 'prohibits:name'],
            'name' => ['nullable', 'string', Input::rule('storageBucket')],
        ]);
        $on = StorageWebsites::turnOn($website, $data['bucketId'] ?? null, $data['name'] ?? null);
        $what = $on['created'] ? 'new bucket' : 'bucket';
        Audit::record($request, 'Turned on website storage', "{$website->name}: {$what} {$on['bucket']->name}, key {$on['key']->name}", $website->customer_id);

        return response()->json(['storage' => StorageWebsites::present($website), 'jobs' => self::jobs($on['jobs'])], 202);
    }

    /**
     * Turns off the storage of the website. The key goes. The bucket and its objects stay, as
     * a bucket of the customer. The website starts again with no storage variables.
     */
    public function destroy(Request $request, string $websiteId): JsonResponse
    {
        $website = $this->changeable($request, $websiteId);
        $jobs = StorageWebsites::turnOff($website);
        $jobs[] = StorageWebsites::applyVariables($website, 'Remove storage variables');
        Audit::record($request, 'Turned off website storage', $website->name, $website->customer_id);

        return response()->json(['jobs' => self::jobs($jobs)], 202);
    }

    /**
     * A website that the panel made, of a customer that is not suspended. A member with a list
     * of websites cannot change the buckets and the keys of the account (EnsureWebsiteList).
     */
    private function changeable(Request $request, string $websiteId): Website
    {
        abort_if((bool) $request->user()->limited_websites, 403, 'Your access is limited to some websites of the account, so you cannot change the storage of the account. Ask a manager of the account.');
        $website = $this->findWebsite($request, $websiteId);
        WebsiteController::refuseFailed($website);
        abort_if($website->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension before you change the storage of a website.');

        return $website;
    }

    /**
     * @param  list<AgentJob>  $jobs
     * @return list<JobResource>
     */
    private static function jobs(array $jobs): array
    {
        return array_map(fn (AgentJob $job) => new JobResource($job), $jobs);
    }
}
