<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Non-Filament guests (the webmail) go to the webmail login.
        // Filament's own Authenticate middleware keeps redirecting to /admin/login.
        $middleware->redirectGuestsTo(fn () => route('mail.login'));
        $middleware->redirectUsersTo(fn () => route('mail.inbox'));
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
