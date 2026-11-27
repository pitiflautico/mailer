<?php

namespace App\Http\Middleware;

use App\Webmail\WebmailAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends the session as soon as the admin deactivates the user, the mailbox,
 * or the mailbox's webmail access.
 */
class EnsureWebmailAccess
{
    public function __construct(private readonly WebmailAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() === null || $this->access->userMayUseWebmail($request->user())) {
            return $next($request);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $message = 'Ya no tienes acceso al webmail. Pídeselo al administrador.';

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $message], 401);
        }

        return redirect()->route('mail.login')->withErrors(['email' => $message]);
    }
}
