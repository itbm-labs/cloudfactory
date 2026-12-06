<?php

use App\Http\Controllers\Api\SecretAccountController;
use App\Http\Controllers\Api\SecretRefController;
use Illuminate\Support\Facades\Route;

// Secret managers (docs/secret-managers.md).
Route::middleware(['signed-in', 'scope:websites'])->group(function () {
    Route::get('secret-accounts', [SecretAccountController::class, 'index']);
    Route::post('secret-accounts', [SecretAccountController::class, 'store'])->middleware('throttle:secret-checks');
    Route::patch('secret-accounts/{id}', [SecretAccountController::class, 'update'])->middleware('throttle:secret-checks');
    Route::delete('secret-accounts/{id}', [SecretAccountController::class, 'destroy']);
    Route::post('secret-accounts/{id}/check', [SecretAccountController::class, 'check'])->middleware('throttle:secret-checks');
    Route::patch('projects/{id}/secret-references', [SecretRefController::class, 'project']);
    Route::patch('project-environments/{id}/secret-references', [SecretRefController::class, 'environment']);
    Route::patch('websites/{websiteId}/deploy/secret-references', [SecretRefController::class, 'deploy']);
    Route::get('websites/{websiteId}/secret-references', [SecretRefController::class, 'index']);
    Route::patch('websites/{websiteId}/secret-references', [SecretRefController::class, 'website']);
    Route::post('websites/{websiteId}/secret-references/apply', [SecretRefController::class, 'apply'])->middleware('throttle:secret-checks');
});
