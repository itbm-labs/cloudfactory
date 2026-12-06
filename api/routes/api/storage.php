<?php

use App\Http\Controllers\Api\StorageBucketController;
use App\Http\Controllers\Api\StorageInstanceController;
use App\Http\Controllers\Api\StorageKeyController;
use App\Http\Controllers\Api\StorageObjectController;
use App\Http\Controllers\Api\StorageServerController;
use App\Http\Controllers\Api\WebsiteStorageController;
use Illuminate\Support\Facades\Route;

// Storage servers, storage instances, buckets and keys (docs/storage.md).
Route::middleware(['signed-in', 'admin', 'scope:servers'])->group(function () {
    // Sets up storage on a server with the storage role.
    Route::put('servers/{id}/storage', [StorageServerController::class, 'update']);
});

Route::middleware(['signed-in', 'scope:storage'])->group(function () {
    Route::get('storage-buckets', [StorageBucketController::class, 'index']);
    Route::post('storage-buckets', [StorageBucketController::class, 'store'])->middleware('throttle:30,1,post-storage-buckets');
    Route::get('storage-buckets/{id}', [StorageBucketController::class, 'show']);
    Route::patch('storage-buckets/{id}', [StorageBucketController::class, 'update']);
    Route::delete('storage-buckets/{id}', [StorageBucketController::class, 'destroy']);
    Route::post('storage-buckets/{id}/links', [StorageObjectController::class, 'link'])->middleware('throttle:300,1,post-storage-buckets-x-links');
    Route::get('storage-buckets/{id}/objects', [StorageObjectController::class, 'index'])->middleware('throttle:120,1,get-storage-buckets-x-objects');
    Route::delete('storage-buckets/{id}/objects', [StorageObjectController::class, 'destroy'])->middleware('throttle:300,1,delete-storage-buckets-x-objects');
    Route::post('storage-buckets/{id}/retry', [StorageBucketController::class, 'retry']);
    Route::get('storage-instances', [StorageInstanceController::class, 'index']);
    Route::post('storage-instances', [StorageInstanceController::class, 'store']);
    Route::get('storage-instances/{id}', [StorageInstanceController::class, 'show']);
    Route::patch('storage-instances/{id}', [StorageInstanceController::class, 'update']);
    Route::delete('storage-instances/{id}', [StorageInstanceController::class, 'destroy']);
    Route::post('storage-instances/{id}/retry', [StorageInstanceController::class, 'retry']);
    Route::get('storage-keys', [StorageKeyController::class, 'index']);
    Route::post('storage-keys', [StorageKeyController::class, 'store'])->middleware('throttle:30,1,post-storage-keys');
    Route::get('storage-keys/{id}', [StorageKeyController::class, 'show']);
    Route::patch('storage-keys/{id}', [StorageKeyController::class, 'update']);
    Route::delete('storage-keys/{id}', [StorageKeyController::class, 'destroy']);
    Route::post('storage-keys/{id}/retry', [StorageKeyController::class, 'retry']);
});

// The storage of a website: a bucket and a key in its environment variables. The routes have the
// websites scope and the access rules of the website. A change makes or removes a bucket and a
// key of the customer, so it also needs the storage scope.
Route::middleware(['signed-in', 'scope:websites'])->group(function () {
    Route::get('websites/{websiteId}/storage', [WebsiteStorageController::class, 'show']);
    Route::post('websites/{websiteId}/storage', [WebsiteStorageController::class, 'store'])->middleware(['scope:storage', 'throttle:10,1,post-websites-x-storage']);
    Route::delete('websites/{websiteId}/storage', [WebsiteStorageController::class, 'destroy'])->middleware('scope:storage');
});
