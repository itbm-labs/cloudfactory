<?php

use App\Http\Controllers\Api\NotificationChannelController;
use Illuminate\Support\Facades\Route;

// The chat and webhook channels of notifications (docs/notification-channels.md). A personal
// channel needs the scope notifications or the scope tokens of the own account, as the own
// email preferences. The controller asks for notifications:write for the account and panel
// channels.
Route::middleware(['signed-in', 'scope:notifications,tokens'])->group(function () {
    Route::get('notification-channels', [NotificationChannelController::class, 'index']);
    Route::post('notification-channels', [NotificationChannelController::class, 'store'])->middleware('throttle:30,1,post-notification-channels');
    Route::patch('notification-channels/{id}', [NotificationChannelController::class, 'update'])->middleware('throttle:30,1,patch-notification-channels-x');
    Route::delete('notification-channels/{id}', [NotificationChannelController::class, 'destroy']);
    Route::post('notification-channels/{id}/test', [NotificationChannelController::class, 'test'])->middleware('throttle:10,1,post-notification-channels-x-test');
});
