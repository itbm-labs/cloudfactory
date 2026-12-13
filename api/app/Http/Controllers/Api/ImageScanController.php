<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\Image;
use App\Models\ImageScan;
use App\Models\Setting;
use App\Models\Website;
use App\Services\Audit;
use App\Services\ImageScans;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The vulnerability scans of the images (App\Services\ImageScans): the result of a scan, a scan
 * now, and the settings. A scan is a job of a website that runs the image.
 */
class ImageScanController extends Controller
{
    use Concerns;

    public function __construct(private ImageScans $scans) {}

    /** The result of a scan. Only the administrators see the scans of their own images. */
    public function show(Request $request, string $id): JsonResponse
    {
        $visible = $request->user()->visibleCustomerIds();
        $scan = ImageScan::query()
            ->when($visible !== null, fn ($q) => $q->whereNotNull('customer_id')->whereIn('customer_id', $visible))
            ->findOrFail($id);

        return response()->json(ImageScans::forApi($request, $scan));
    }

    /** Scans the current version of an image of an administrator now. */
    public function scanImage(Request $request, string $id): JsonResponse
    {
        return $this->scanOf($request, Image::whereNull('customer_id')->where('custom', true)->findOrFail($id));
    }

    /** Scans the current version of a container image of a customer now. */
    public function scanContainerImage(Request $request, string $id): JsonResponse
    {
        $visible = $request->user()->visibleCustomerIds();
        $image = Image::with('customer')->whereNotNull('customer_id')
            ->when($visible !== null, fn ($q) => $q->whereIn('customer_id', $visible))
            ->findOrFail($id);
        abort_if($image->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension first.');

        return $this->scanOf($request, $image);
    }

    /** The result of the scan of the image that a deploy built for a release. */
    public function release(Request $request, string $websiteId, string $releaseId): JsonResponse
    {
        $release = $this->findWebsite($request, $websiteId)->releases()->findOrFail($releaseId);
        $scan = $release->imageScan;
        abort_if($scan === null, 404, 'The image of this release has no scan.');

        return response()->json(ImageScans::forApi($request, $scan));
    }

    /** Scans the image that a deploy built for a release now. */
    public function scanRelease(Request $request, string $websiteId, string $releaseId): JsonResponse
    {
        $website = $this->findWebsite($request, $websiteId);
        WebsiteController::refuseFailed($website);
        abort_if($website->customer?->isSuspended() ?? false, 409, 'This customer is suspended. Lift the suspension first.');
        $release = $website->releases()->findOrFail($releaseId);
        $subject = ImageScans::releaseSubject($website, $release);
        abort_if($subject === null, 409, 'This release has no image on the server. Only a release of a deploy that built an image has one.');
        abort_unless(ImageScans::scannable($website), 409, 'The website is not ready. Wait until it runs or is stopped.');

        return $this->startScan($request, $website, $subject, "{$website->name}: release {$release->id}");
    }

    /** @return array{enabled: bool} */
    public function settings(): JsonResponse
    {
        return response()->json(['enabled' => ImageScans::enabled()]);
    }

    /** Turns the scans on or off. The results of the scans stay. */
    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        if ((bool) $data['enabled'] !== ImageScans::enabled()) {
            Setting::put(ImageScans::SETTING, ['enabled' => (bool) $data['enabled']]);
            Audit::record($request, $data['enabled'] ? 'Turned on image scans' : 'Turned off image scans');
        }

        return response()->json(['enabled' => ImageScans::enabled()]);
    }

    /**
     * Scans the current version of an image on a website that runs it. The agent pulled the
     * image for that website, so the scan needs no registry.
     */
    private function scanOf(Request $request, Image $image): JsonResponse
    {
        abort_unless(preg_match('/^sha256:[0-9a-f]{64}$/', (string) $image->digest), 409, 'The panel does not know the digest of this image. Check the image for updates first.');
        $website = ImageScans::websiteFor($image);
        abort_if($website === null, 409, 'No website runs the current version of this image. A scan needs a website that runs it and is running or stopped.');

        return $this->startScan($request, $website, ImageScans::subject($website), "{$image->reference}:{$image->tag}");
    }

    /** @param  array<string, mixed>|null  $subject */
    private function startScan(Request $request, Website $website, ?array $subject, string $target): JsonResponse
    {
        abort_unless(ImageScans::enabled(), 409, 'The image scans are off. An administrator can turn them on on the page Images and updates.');
        abort_if($subject === null, 409, 'The panel cannot scan the image of this website.');
        $last = ImageScans::find($subject);
        abort_if($last?->state === ImageScan::RUNNING && ImageScans::jobOpen($last), 409, 'A scan of this image runs. Wait until it is complete.');
        abort_if(ImageScans::openOn($website->server_id) >= ImageScans::PER_SERVER, 409, 'The server has '.ImageScans::PER_SERVER.' image scans that wait or run. Wait until a scan is complete.');
        [$scan, $job] = $this->scans->start($website, $subject, ImageScan::MANUAL);
        Audit::record($request, 'Started image scan', $target, $subject['customer_id']);

        return response()->json(['scan' => ImageScans::forApi($request, $scan), 'job' => new JobResource($job->refresh())], 202);
    }
}
