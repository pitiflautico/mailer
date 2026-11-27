<?php

namespace App\Http\Controllers\Webmail;

use App\Http\Controllers\Controller;
use App\Webmail\Auth\MailboxAuthenticator;
use App\Webmail\Auth\WebmailAccessDenied;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly MailboxAuthenticator $mailboxes) {}

    public function show(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['boolean'],
        ]);

        $throttleKey = Str::lower($credentials['email']).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'email' => __('Demasiados intentos. Prueba de nuevo en :seconds segundos.', [
                    'seconds' => RateLimiter::availableIn($throttleKey),
                ]),
            ]);
        }

        $attempt = Auth::attempt(
            ['email' => $credentials['email'], 'password' => $credentials['password'], 'is_active' => true],
            $request->boolean('remember'),
        );

        if (! $attempt) {
            $attempt = $this->attemptMailbox($credentials, $request->boolean('remember'), $throttleKey);
        }

        if (! $attempt) {
            RateLimiter::hit($throttleKey);

            throw ValidationException::withMessages([
                'email' => __('Email o contraseña incorrectos.'),
            ]);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();

        return redirect()->intended(route('mail.inbox'));
    }

    /** Nebulio mailbox sign-in: mailbox address + mailbox password, if the admin allows it. */
    private function attemptMailbox(array $credentials, bool $remember, string $throttleKey): bool
    {
        try {
            $user = $this->mailboxes->attempt($credentials['email'], $credentials['password']);
        } catch (WebmailAccessDenied) {
            RateLimiter::hit($throttleKey);

            throw ValidationException::withMessages([
                'email' => __('Tu buzón no tiene acceso al webmail. Pídeselo al administrador.'),
            ]);
        }

        if ($user === null) {
            return false;
        }

        Auth::login($user, $remember);

        return true;
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('mail.login');
    }
}
