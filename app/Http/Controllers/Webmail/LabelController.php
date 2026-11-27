<?php

namespace App\Http\Controllers\Webmail;

use App\Http\Controllers\Controller;
use App\Models\MailFolder;
use App\Webmail\Actions\LabelService;
use App\Webmail\Actions\Ownership;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LabelController extends Controller
{
    public function __construct(
        private readonly LabelService $labels,
        private readonly Ownership $ownership,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:100'],
        ]);

        $account = $this->ownership->account($request->user(), (int) $data['account_id']);

        return response()->json($this->payload($this->labels->create($account, $data['name'])), 201);
    }

    public function update(Request $request, int $folder): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        $model = $this->ownership->folder($request->user(), $folder);

        return response()->json($this->payload($this->labels->rename($model, $data['name'])));
    }

    public function destroy(Request $request, int $folder): JsonResponse
    {
        $this->labels->delete($this->ownership->folder($request->user(), $folder));

        return response()->json(['deleted' => true]);
    }

    /** Matches the `Folder` type in resources/js/types/mail.ts. */
    private function payload(MailFolder $folder): array
    {
        return [
            'id' => $folder->id,
            'account_id' => $folder->mail_account_id,
            'path' => $folder->path,
            'name' => $folder->name,
            'role' => $folder->role?->value,
            'total_count' => $folder->total_count,
            'unseen_count' => $folder->unseen_count,
        ];
    }
}
