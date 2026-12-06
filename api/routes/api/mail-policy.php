<?php

use App\Http\Controllers\Api\MailPolicyController;
use Illuminate\Support\Facades\Route;

// The policy of a mail domain: the catch-all address and the sender rules. Each change starts a
// job that sends all of the policy of the domain to the mail server.
Route::middleware(['signed-in', 'scope:mail'])->group(function () {
    Route::put('mail/domains/{id}/catch-all', [MailPolicyController::class, 'catchAll'])->middleware('throttle:mail-changes');
    Route::get('mail/domains/{id}/sender-rules', [MailPolicyController::class, 'senderRules']);
    Route::post('mail/domains/{id}/sender-rules', [MailPolicyController::class, 'storeSenderRules'])->middleware('throttle:mail-changes');
    Route::delete('mail/sender-rules/{id}', [MailPolicyController::class, 'destroySenderRule'])->middleware('throttle:mail-changes');
});
