<?php

use App\Http\Controllers\Api\SupportSessionController;
use Illuminate\Support\Facades\Route;

// Sign in as a customer (docs/security.md#support-sessions).
Route::middleware(['signed-in', 'scope:users'])->group(function () {
    Route::post('users/{id}/support-session', [SupportSessionController::class, 'store'])->whereNumber('id')->middleware('throttle:10,1,post-users-x-support-session');
});
