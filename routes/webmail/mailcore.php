<?php

use App\Http\Controllers\Webmail\MailcoreMailboxController;
use Illuminate\Support\Facades\Route;

// Admin-only access to this server's mailboxes through the Dovecot master user.
Route::prefix('api')->name('api.')->group(function () {
    Route::get('/mailcore/mailboxes', [MailcoreMailboxController::class, 'index'])->name('mailcore.mailboxes');
    Route::post('/mailcore/mailboxes/{mailbox}/connect', [MailcoreMailboxController::class, 'connect'])
        ->middleware('throttle:20,1')
        ->name('mailcore.connect');
});
