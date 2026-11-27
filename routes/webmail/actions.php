<?php

use App\Http\Controllers\Webmail\ActionController;
use App\Http\Controllers\Webmail\ContactController;
use App\Http\Controllers\Webmail\DraftController;
use App\Http\Controllers\Webmail\LabelController;
use App\Http\Controllers\Webmail\SendController;
use Illuminate\Support\Facades\Route;

// Loaded inside the /mail group (auth + Inertia). Final URLs: /mail/api/*, names mail.api.*
Route::prefix('api')->name('api.')->group(function () {
    Route::post('/messages/actions', ActionController::class)->name('messages.actions');

    Route::post('/labels', [LabelController::class, 'store'])->name('labels.store');
    Route::patch('/labels/{folder}', [LabelController::class, 'update'])->whereNumber('folder')->name('labels.update');
    Route::delete('/labels/{folder}', [LabelController::class, 'destroy'])->whereNumber('folder')->name('labels.destroy');

    Route::post('/send', SendController::class)->name('send');

    Route::post('/drafts', [DraftController::class, 'store'])->name('drafts.store');
    Route::delete('/drafts/{id}', [DraftController::class, 'destroy'])->whereNumber('id')->name('drafts.destroy');

    Route::get('/contacts', ContactController::class)->name('contacts');
});
