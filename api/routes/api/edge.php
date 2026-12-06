<?php

use App\Http\Controllers\Api\AccessController;
use App\Http\Controllers\Api\CacheController;
use App\Http\Controllers\Api\EdgePageController;
use App\Http\Controllers\Api\MaintenanceController;
use App\Http\Controllers\Api\StaticCopyController;
use Illuminate\Support\Facades\Route;

// The settings of each website in the edge proxy that are not its protection, and the pages
// that the visitors see in place of a website (docs/edge.md).
Route::middleware(['signed-in', 'scope:websites'])->group(function () {
    Route::get('websites/{websiteId}/access', [AccessController::class, 'show']);
    Route::patch('websites/{websiteId}/access', [AccessController::class, 'update']);
    Route::post('websites/{websiteId}/access/sign-out', [AccessController::class, 'signOut']);
    Route::post('websites/{websiteId}/access/ticket', [AccessController::class, 'ticket'])->middleware('throttle:60,1,post-access-ticket');
    Route::get('websites/{websiteId}/cache', [CacheController::class, 'show']);
    Route::patch('websites/{websiteId}/cache', [CacheController::class, 'update']);
    Route::post('websites/{websiteId}/cache/purge', [CacheController::class, 'purge'])->middleware('throttle:30,1,post-cache-purge');
    Route::get('websites/{websiteId}/maintenance', [MaintenanceController::class, 'show']);
    Route::patch('websites/{websiteId}/maintenance', [MaintenanceController::class, 'update']);
    Route::get('websites/{websiteId}/maintenance/page', [MaintenanceController::class, 'page']);
    Route::get('websites/{websiteId}/static-copy', [StaticCopyController::class, 'show']);
    Route::patch('websites/{websiteId}/static-copy', [StaticCopyController::class, 'update']);
    Route::post('websites/{websiteId}/static-copy/publish', [StaticCopyController::class, 'publish'])->middleware('throttle:10,1,post-static-copy-publish');
});

// An administrator changes the pages of the default brand. A reseller changes the pages of its brand.
Route::middleware(['signed-in', 'scope:customers'])->group(function () {
    Route::get('edge-pages', [EdgePageController::class, 'show']);
    Route::put('edge-pages', [EdgePageController::class, 'update'])->middleware('throttle:10,1,put-edge-pages');
    Route::post('edge-pages/preview', [EdgePageController::class, 'preview'])->middleware('throttle:120,1,post-edge-pages-preview');
});
