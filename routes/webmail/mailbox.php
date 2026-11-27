<?php

use App\Http\Controllers\Webmail\MailboxController;
use Illuminate\Support\Facades\Route;

// Loaded inside the /mail group (auth + Inertia). JSON read API: /mail/api/*
Route::prefix('api')->name('api.')->group(function () {
    Route::get('/folders', [MailboxController::class, 'folders'])->name('folders');
    Route::get('/conversations', [MailboxController::class, 'conversations'])->name('conversations');
    Route::get('/messages/{id}/thread', [MailboxController::class, 'thread'])->whereNumber('id')->name('messages.thread');
    Route::get('/messages/{id}/attachments/{index}', [MailboxController::class, 'attachment'])
        ->whereNumber(['id', 'index'])->name('messages.attachments.show');
    Route::post('/accounts/{id}/sync', [MailboxController::class, 'sync'])->whereNumber('id')->name('accounts.sync');
});
