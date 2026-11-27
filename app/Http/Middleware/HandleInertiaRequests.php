<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

/**
 * Inertia middleware for the webmail SPA only.
 *
 * It is attached to the webmail route group (not to the global "web" group)
 * so the Filament admin panel keeps its own, unrelated middleware stack.
 */
class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'webmail';

    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    // Adding accounts is an admin feature; mailbox users only see their own.
                    'can_add_accounts' => $user->isAdmin(),
                ] : null,
            ],
        ];
    }
}
