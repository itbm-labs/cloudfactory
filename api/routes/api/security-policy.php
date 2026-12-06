<?php

use App\Http\Controllers\Api\SecurityPolicyController;
use Illuminate\Support\Facades\Route;

// Session controls of the panel (docs/security.md#session-controls).
Route::middleware(['signed-in', 'admin', 'scope:platform'])->group(function () {
    Route::get('security-policy', [SecurityPolicyController::class, 'show']);
    Route::put('security-policy', [SecurityPolicyController::class, 'update'])->middleware('throttle:10,1,put-security-policy');
});
