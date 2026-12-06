<?php

use App\Http\Controllers\Api\AppController;
use Illuminate\Support\Facades\Route;

// The catalogue of the apps of the app packs (docs/packs.md#the-app-contract-cf-app1). A customer
// installs an app in a new website (POST /v1/websites with "app").
Route::middleware(['signed-in', 'scope:websites'])->group(function () {
    Route::get('apps', [AppController::class, 'index']);
});
