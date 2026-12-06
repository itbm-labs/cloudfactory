<?php

use App\Http\Controllers\Api\MailLogController;
use Illuminate\Support\Facades\Route;

// The delivery log of the mail server. Each search starts a command on the server, as the logs
// of a website do.
Route::middleware(['signed-in', 'scope:mail'])->group(function () {
    Route::get('mail/domains/{id}/logs', [MailLogController::class, 'domain'])->middleware('throttle:site-tools');
});

Route::middleware(['signed-in', 'admin', 'scope:servers'])->group(function () {
    Route::get('servers/{id}/mail/logs', [MailLogController::class, 'server'])->middleware('throttle:site-tools');
});
