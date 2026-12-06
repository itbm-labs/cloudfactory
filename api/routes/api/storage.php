<?php

use App\Http\Controllers\Api\StorageInstanceController;
use App\Http\Controllers\Api\StorageServerController;
use Illuminate\Support\Facades\Route;

// Storage servers and storage instances (docs/storage.md).
Route::middleware(['signed-in', 'admin', 'scope:servers'])->group(function () {
    // Sets up storage on a server with the storage role.
    Route::put('servers/{id}/storage', [StorageServerController::class, 'update']);
});

Route::middleware(['signed-in', 'scope:storage'])->group(function () {
    Route::get('storage-instances', [StorageInstanceController::class, 'index']);
    Route::post('storage-instances', [StorageInstanceController::class, 'store']);
    Route::get('storage-instances/{id}', [StorageInstanceController::class, 'show']);
    Route::patch('storage-instances/{id}', [StorageInstanceController::class, 'update']);
    Route::delete('storage-instances/{id}', [StorageInstanceController::class, 'destroy']);
    Route::post('storage-instances/{id}/retry', [StorageInstanceController::class, 'retry']);
});
