<?php

use App\Http\Controllers\Api\PhpIniController;
use Illuminate\Support\Facades\Route;

// The php.ini settings that a website can change (docs/php.md).
Route::middleware(['signed-in', 'scope:websites'])->group(function () {
    Route::get('php-ini-settings', [PhpIniController::class, 'index']);
});
