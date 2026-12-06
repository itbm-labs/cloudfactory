<?php

use App\Http\Controllers\Api\SessionController;
use Illuminate\Support\Facades\Route;

// Session controls: the sign-in sessions of the user (docs/security.md#session-controls).
Route::middleware(['signed-in', 'scope:tokens'])->group(function () {
    Route::get('me/sessions', [SessionController::class, 'index']);
    Route::delete('me/sessions', [SessionController::class, 'destroyOthers']);
    Route::delete('me/sessions/{id}', [SessionController::class, 'destroy'])->whereNumber('id');
});
