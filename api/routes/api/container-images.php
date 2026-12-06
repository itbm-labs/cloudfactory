<?php

use App\Http\Controllers\Api\ContainerImageController;
use Illuminate\Support\Facades\Route;

// The container images of the customers (docs/container-images.md). A new image and a new tag
// make the panel connect to the registry of the customer.
Route::middleware(['signed-in', 'scope:websites'])->group(function () {
    Route::get('container-images', [ContainerImageController::class, 'index']);
    Route::post('container-images', [ContainerImageController::class, 'store'])->middleware('throttle:30,1,post-container-images');
    Route::get('container-images/{id}', [ContainerImageController::class, 'show']);
    Route::patch('container-images/{id}', [ContainerImageController::class, 'update'])->middleware('throttle:30,1,patch-container-images-x');
    Route::delete('container-images/{id}', [ContainerImageController::class, 'destroy']);
});
