<?php

use App\Http\Controllers\Api\StackController;
use Illuminate\Support\Facades\Route;

// Stacks (docs/stacks.md): the websites, the database servers and the network of a project in
// one step. A stack with database servers or a named network also needs databases:write
// (App\Services\Stacks\Stacks).
Route::middleware(['signed-in', 'scope:websites'])->group(function () {
    Route::get('projects/{id}/stack', [StackController::class, 'show']);
    Route::post('stacks', [StackController::class, 'apply'])->middleware('throttle:10,1,post-stacks');
    Route::post('stacks/preview', [StackController::class, 'preview'])->middleware('throttle:30,1,post-stacks-preview');
});
