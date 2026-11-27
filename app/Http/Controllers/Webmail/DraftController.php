<?php

namespace App\Http\Controllers\Webmail;

use App\Http\Controllers\Controller;
use App\Http\Requests\Webmail\DraftRequest;
use App\Webmail\Actions\Ownership;
use App\Webmail\Compose\DraftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DraftController extends Controller
{
    public function store(DraftRequest $request, DraftService $drafts, Ownership $ownership): JsonResponse
    {
        return response()->json($drafts->save($request->toComposeData($ownership)));
    }

    public function destroy(Request $request, DraftService $drafts, int $id): JsonResponse
    {
        $drafts->delete($request->user()->id, $id);

        return response()->json(['deleted' => true]);
    }
}
