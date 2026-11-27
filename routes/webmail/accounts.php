<?php

use App\Http\Controllers\Webmail\AccountController;
use Illuminate\Support\Facades\Route;

// Loaded inside the /mail group with `auth` + Inertia (see routes/web.php).
Route::get('/settings/accounts', [AccountController::class, 'page'])->name('settings.accounts');

Route::prefix('api')->name('api.')->group(function () {
    Route::get('/providers', [AccountController::class, 'providers'])->name('providers');
    Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');
    Route::post('/accounts/test', [AccountController::class, 'test'])->name('accounts.test');
    Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
    Route::patch('/accounts/{account}', [AccountController::class, 'update'])->name('accounts.update');
    Route::delete('/accounts/{account}', [AccountController::class, 'destroy'])->name('accounts.destroy');
});
