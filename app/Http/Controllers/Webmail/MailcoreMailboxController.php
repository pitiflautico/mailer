<?php

namespace App\Http\Controllers\Webmail;

use App\Http\Controllers\Controller;
use App\Models\Mailbox;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\MailcoreAccountLinker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Admin-only: list this server's mailboxes and open them in the webmail. */
class MailcoreMailboxController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $linked = $request->user()->mailAccounts()
            ->where('incoming_driver', 'mailcore')
            ->pluck('id', 'email');

        $mailboxes = Mailbox::query()
            ->orderBy('email')
            ->get(['id', 'email', 'is_active', 'quota_mb', 'used_mb'])
            ->map(fn (Mailbox $mailbox) => [
                'id' => $mailbox->id,
                'email' => $mailbox->email,
                'is_active' => $mailbox->is_active,
                'quota_mb' => $mailbox->quota_mb,
                'used_mb' => $mailbox->used_mb,
                'account_id' => $linked[$mailbox->email] ?? null,
            ]);

        return response()->json($mailboxes);
    }

    public function connect(Request $request, Mailbox $mailbox, MailcoreAccountLinker $linker): JsonResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);

        try {
            $account = $linker->link($request->user(), $mailbox);
        } catch (ConnectionFailed $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json(['account_id' => $account->id]);
    }
}
