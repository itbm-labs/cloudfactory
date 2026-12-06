<?php

use App\Http\Controllers\Api\TeamController;
use Illuminate\Support\Facades\Route;

// The members of the own account of the user, and their team roles (docs/security.md#team-roles).
Route::middleware(['signed-in', 'scope:team'])->group(function () {
    Route::get('team', [TeamController::class, 'index']);
    Route::post('team', [TeamController::class, 'store'])->middleware('throttle:30,1,post-team');
    Route::patch('team/{id}', [TeamController::class, 'update'])->whereNumber('id')->middleware('throttle:30,1,patch-team-x');
    Route::delete('team/{id}', [TeamController::class, 'destroy'])->whereNumber('id');
    Route::post('team/{id}/sign-out', [TeamController::class, 'signOut'])->whereNumber('id')->middleware('throttle:30,1,post-team-x-sign-out');
});
