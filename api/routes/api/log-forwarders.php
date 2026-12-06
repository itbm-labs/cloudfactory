<?php

use App\Http\Controllers\Api\LogForwarderController;
use Illuminate\Support\Facades\Route;

// The log forwarders of a website (docs/log-forwarding.md).
Route::middleware(['signed-in', 'scope:websites'])->group(function () {
    Route::get('websites/{websiteId}/log-forwarders', [LogForwarderController::class, 'index']);
    Route::post('websites/{websiteId}/log-forwarders', [LogForwarderController::class, 'store']);
    Route::patch('websites/{websiteId}/log-forwarders/{forwarderId}', [LogForwarderController::class, 'update']);
    Route::delete('websites/{websiteId}/log-forwarders/{forwarderId}', [LogForwarderController::class, 'destroy']);
    // Each request makes the agent connect to the destination.
    Route::post('websites/{websiteId}/log-forwarders/{forwarderId}/test', [LogForwarderController::class, 'test'])->middleware('throttle:10,1,post-websites-x-log-forwarders-x-test');
});
