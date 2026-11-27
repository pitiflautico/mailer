<?php

namespace App\Http\Controllers\Webmail;

use App\Http\Controllers\Controller;
use App\Http\Requests\Webmail\SendRequest;
use App\Webmail\Actions\Ownership;
use App\Webmail\Compose\SendService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\RateLimiter;

class SendController extends Controller
{
    public function __invoke(SendRequest $request, SendService $service, Ownership $ownership): JsonResponse
    {
        $data = $request->toComposeData($ownership);

        // Per user (not per IP): the webmail account is what we protect from abuse.
        $key = 'webmail-send:'.$request->user()->id;
        $max = (int) config('webmail.compose.send_per_minute', 30);

        if (RateLimiter::tooManyAttempts($key, $max)) {
            return response()->json([
                'message' => 'Demasiados envíos seguidos. Inténtalo de nuevo en '.RateLimiter::availableIn($key).' s.',
            ], 429);
        }

        RateLimiter::hit($key, 60);

        return response()->json($service->send($data));
    }
}
