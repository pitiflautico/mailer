<?php

namespace App\Http\Controllers\Webmail;

use App\Http\Controllers\Controller;
use App\Webmail\Compose\ContactService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContactController extends Controller
{
    public function __invoke(Request $request, ContactService $contacts): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return response()->json($contacts->suggest($request->user(), $data['q'] ?? ''));
    }
}
