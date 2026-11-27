<?php

use App\Http\Controllers\ConsentController;
use App\Http\Controllers\HealthCheckController;
use App\Http\Controllers\UnsubscribeController;
use App\Http\Controllers\Webmail\AuthController as WebmailAuthController;
use App\Http\Middleware\EnsureWebmailAccess;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return redirect('/admin');
});

// Health Check (public)
Route::get('/status', [HealthCheckController::class, 'index'])->name('status');

// Unsubscribe routes (public)
Route::prefix('unsubscribe')->name('unsubscribe.')->group(function () {
    Route::get('/{token}', [UnsubscribeController::class, 'show'])->name('confirm');
    Route::post('/{token}', [UnsubscribeController::class, 'process'])->name('process');
    Route::post('/one-click/{token}', [UnsubscribeController::class, 'oneClick'])->name('one-click');
});

// Consent routes (public)
Route::prefix('consent')->name('consent.')->group(function () {
    Route::get('/{email}', [ConsentController::class, 'show'])->name('show');
    Route::post('/grant', [ConsentController::class, 'grant'])->name('grant');
    Route::get('/verify/{token}', [ConsentController::class, 'verify'])->name('verify');
    Route::post('/revoke', [ConsentController::class, 'revoke'])->name('revoke');
});

// Webmail SPA (Inertia + React). Kept independent from the Filament admin.
Route::middleware(HandleInertiaRequests::class)
    ->prefix('mail')
    ->name('mail.')
    ->group(function () {
        Route::middleware('guest')->group(function () {
            Route::get('/login', [WebmailAuthController::class, 'show'])->name('login');
            Route::post('/login', [WebmailAuthController::class, 'store'])->name('login.store');
        });

        Route::middleware(['auth', EnsureWebmailAccess::class])->group(function () {
            Route::get('/', fn () => Inertia::render('Mail/Inbox'))->name('inbox');
            Route::post('/logout', [WebmailAuthController::class, 'destroy'])->name('logout');

            // One route file per feature (accounts, sync, actions...) so
            // feature branches never edit the same lines. See docs/webmail/CONTRACT.md.
            foreach (glob(base_path('routes/webmail/*.php')) ?: [] as $featureRoutes) {
                require $featureRoutes;
            }
        });
    });
