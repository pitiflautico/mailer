<?php

namespace App\Http\Controllers\Webmail;

use App\Http\Controllers\Controller;
use App\Http\Requests\Webmail\ActionRequest;
use App\Webmail\Actions\MessageActionService;
use Illuminate\Http\JsonResponse;

class ActionController extends Controller
{
    public function __invoke(ActionRequest $request, MessageActionService $service): JsonResponse
    {
        $affected = $service->handle(
            $request->user(),
            array_map('intval', $request->validated('ids')),
            $request->validated('action'),
            $request->validated('target_folder_id') !== null ? (int) $request->validated('target_folder_id') : null,
        );

        return response()->json(['affected' => $affected]);
    }
}
