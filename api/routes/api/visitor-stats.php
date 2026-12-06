<?php

use App\Http\Controllers\Api\VisitorStatsController;
use Illuminate\Support\Facades\Route;

// The visitor statistics of a website (docs/visitor-statistics.md).
Route::middleware(['signed-in', 'scope:websites'])->group(function () {
    // Each request reads up to 400 files of days on the server of the website.
    Route::get('websites/{websiteId}/visitor-stats', [VisitorStatsController::class, 'show'])->middleware('throttle:site-tools');
    Route::put('websites/{websiteId}/visitor-stats', [VisitorStatsController::class, 'update']);
});
