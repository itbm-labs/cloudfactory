<?php

use App\Http\Controllers\Api\ImageScanController;
use Illuminate\Support\Facades\Route;

// The vulnerability scans of the images (docs/image-scans.md). A scan is a job of a website
// that runs the image. The settings route is before "image-scans/{id}".
Route::middleware(['signed-in', 'admin', 'scope:images'])->group(function () {
    Route::get('image-scans/settings', [ImageScanController::class, 'settings']);
    Route::put('image-scans/settings', [ImageScanController::class, 'updateSettings']);
    Route::post('images/{id}/scan', [ImageScanController::class, 'scanImage'])->middleware('throttle:10,1,post-images-x-scan');
});

// The result of a scan of an image of an administrator, of a customer or of a release.
Route::middleware(['signed-in', 'scope:websites,images'])->group(function () {
    Route::get('image-scans/{id}', [ImageScanController::class, 'show']);
});

Route::middleware(['signed-in', 'scope:websites'])->group(function () {
    Route::post('container-images/{id}/scan', [ImageScanController::class, 'scanContainerImage'])->middleware('throttle:10,1,post-container-images-x-scan');
    Route::get('websites/{websiteId}/deploy/releases/{releaseId}/scan', [ImageScanController::class, 'release']);
    Route::post('websites/{websiteId}/deploy/releases/{releaseId}/scan', [ImageScanController::class, 'scanRelease'])->middleware('throttle:10,1,post-websites-x-deploy-releases-x-scan');
});
