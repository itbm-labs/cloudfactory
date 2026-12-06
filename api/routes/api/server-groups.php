<?php

use App\Http\Controllers\Api\ServerGroupController;
use Illuminate\Support\Facades\Route;

// Server groups and the placement of new websites (docs/server-groups.md). The fixed path
// "server-groups/placement" comes before "server-groups/{id}".
Route::middleware(['signed-in', 'admin', 'scope:servers'])->group(function () {
    Route::get('server-groups', [ServerGroupController::class, 'index']);
    Route::post('server-groups', [ServerGroupController::class, 'store']);
    Route::get('server-groups/placement', [ServerGroupController::class, 'placement']);
    Route::put('server-groups/placement', [ServerGroupController::class, 'setPlacement']);
    Route::patch('server-groups/{id}', [ServerGroupController::class, 'update']);
    Route::delete('server-groups/{id}', [ServerGroupController::class, 'destroy']);
});
