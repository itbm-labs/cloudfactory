<?php

use App\Http\Controllers\Api\ProviderServerController;
use App\Http\Controllers\Api\ServerProviderAccountController;
use Illuminate\Support\Facades\Route;

// Servers at cloud providers (docs/plugins.md#server-providers): the accounts at the providers,
// and the new servers that the panel creates there. Only administrators.
Route::middleware(['signed-in', 'admin', 'scope:servers'])->group(function () {
    Route::get('provider-servers', [ProviderServerController::class, 'index']);
    Route::post('provider-servers', [ProviderServerController::class, 'store'])->middleware('throttle:10,1,post-provider-servers');
    Route::delete('provider-servers/{id}', [ProviderServerController::class, 'destroy'])->middleware('throttle:30,1,delete-provider-servers-x');
    Route::get('server-provider-accounts', [ServerProviderAccountController::class, 'index']);
    Route::post('server-provider-accounts', [ServerProviderAccountController::class, 'store'])->middleware('throttle:30,1,post-server-provider-accounts');
    Route::patch('server-provider-accounts/{id}', [ServerProviderAccountController::class, 'update'])->middleware('throttle:30,1,patch-server-provider-accounts-x');
    Route::delete('server-provider-accounts/{id}', [ServerProviderAccountController::class, 'destroy'])->middleware('throttle:30,1,delete-server-provider-accounts-x');
    // Only a user who can create a server needs the catalogue.
    Route::get('server-provider-accounts/{id}/catalogue', [ServerProviderAccountController::class, 'catalogue'])->middleware(['throttle:30,1,get-server-provider-accounts-x-catalogue', 'scope:servers:write']);
});
