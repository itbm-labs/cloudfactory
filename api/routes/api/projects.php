<?php

use App\Http\Controllers\Api\ProjectController;
use Illuminate\Support\Facades\Route;

// Projects, their environments and their shared variables (docs/projects.md).
Route::middleware(['signed-in', 'scope:websites'])->group(function () {
    Route::get('projects', [ProjectController::class, 'index']);
    Route::post('projects', [ProjectController::class, 'store']);
    Route::get('projects/{id}', [ProjectController::class, 'show']);
    Route::patch('projects/{id}', [ProjectController::class, 'update']);
    Route::delete('projects/{id}', [ProjectController::class, 'destroy']);
    Route::patch('projects/{id}/environment', [ProjectController::class, 'environment']);
    Route::post('projects/{id}/environments', [ProjectController::class, 'storeEnvironment']);
    Route::patch('project-environments/{id}', [ProjectController::class, 'updateEnvironment']);
    Route::delete('project-environments/{id}', [ProjectController::class, 'destroyEnvironment']);
    Route::patch('project-environments/{id}/environment', [ProjectController::class, 'environmentVariables']);
    Route::put('websites/{websiteId}/project', [ProjectController::class, 'website']);
});

Route::middleware(['signed-in', 'scope:databases'])->group(function () {
    Route::put('database-servers/{id}/project', [ProjectController::class, 'databaseServer']);
});
