<?php

use App\Http\Controllers\Api\InterfacePreferenceController;
use Illuminate\Support\Facades\Route;

// The theme and the language of the web panel that the user chooses (docs/interface.md).
Route::middleware(['signed-in', 'throttle:30,1,patch-me-interface'])->group(function () {
    Route::patch('me/interface', [InterfacePreferenceController::class, 'update']);
});
