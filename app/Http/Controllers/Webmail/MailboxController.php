<?php

namespace App\Http\Controllers\Webmail;

use App\Http\Controllers\Controller;
use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\MailMessage;
use App\Webmail\Data\AttachmentInfo;
use App\Webmail\Data\MessageContent;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\Html\HtmlCleaner;
use App\Webmail\MailConnector;
use App\Webmail\Query\ConversationQuery;
use App\Webmail\Query\MessageCopies;
use App\Webmail\Sync\AccountSynchronizer;
use App\Webmail\Sync\Snippet;
use App\Webmail\Sync\SyncResult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Read side of the webmail API. Ownership is checked by scoping every lookup
 * to the authenticated user's own accounts (never through Gate/policies:
 * Gate::before grants super_admin everything, and admins must not read other
 * people's mail). Anything not owned is a 404.
 */
class MailboxController extends Controller
{
    private const MAX_THREAD_MESSAGES = 100;

    public function __construct(
        private readonly MailConnector $connector,
        private readonly HtmlCleaner $cleaner,
    ) {}

    public function folders(Request $request): JsonResponse
    {
        $folders = MailFolder::query()
            ->whereIn('mail_account_id', $this->accountIds($request))
            ->orderBy('mail_account_id')->orderBy('path')
            ->get()
            ->map(fn (MailFolder $f) => [
                'id' => $f->id,
                'account_id' => $f->mail_account_id,
                'path' => $f->path,
                'name' => $f->name,
                'role' => $f->role?->value,
                'total_count' => $f->total_count,
                'unseen_count' => $f->unseen_count,
            ]);

        return response()->json($folders->values());
    }

    public function conversations(Request $request, ConversationQuery $query): JsonResponse
    {
        $data = $request->validate([
            'view' => ['nullable', 'string', 'in:'.implode(',', ConversationQuery::VIEWS)],
            'account_id' => ['nullable', 'integer'],
            'folder_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:200'],
            'cursor' => ['nullable', 'string', 'max:200'],
        ]);

        return response()->json($query->run(
            $request->user(),
            $data['view'] ?? 'inbox',
            isset($data['account_id']) ? (int) $data['account_id'] : null,
            isset($data['folder_id']) ? (int) $data['folder_id'] : null,
            $data['q'] ?? null,
            $data['cursor'] ?? null,
        ));
    }

    public function thread(Request $request, int $id): JsonResponse
    {
        $message = $this->ownedMessage($request, $id);
        $account = $message->account;
        $allowImages = $request->boolean('images');

        $rows = MailMessage::query()
            ->where('mail_account_id', $account->id)
            ->where('thread_key', $message->thread_key)
            ->with('folder:id,path')
            ->orderBy('date')->orderBy('id')
            ->limit(self::MAX_THREAD_MESSAGES)
            ->get();

        // One entry per mail: show the copy in the folder it was opened from.
        $rows = MessageCopies::collapse($rows, $message->mail_folder_id);

        try {
            $store = $this->connector->store($account);
            $details = [];

            foreach ($rows as $row) {
                $content = $store->message($row->folder->path, $row->uid);

                if ($content === null) {
                    $row->delete(); // expunged since the last sync

                    continue;
                }

                $details[] = $this->detail($row, $content, $allowImages);
            }
        } catch (ConnectionFailed $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json($details);
    }

    public function attachment(Request $request, int $id, int $index): Response|JsonResponse
    {
        $message = $this->ownedMessage($request, $id);

        try {
            $store = $this->connector->store($message->account);
            $content = $store->message($message->folder->path, $message->uid);
            /** @var AttachmentInfo|null $info */
            $info = collect($content?->attachments ?? [])->firstWhere('index', $index);
            $bytes = $info ? $store->attachment($message->folder->path, $message->uid, $index) : null;
        } catch (ConnectionFailed $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        abort_if($info === null || $bytes === null, 404);

        return response($bytes, 200, [
            // Always a download, never rendered inline from our origin.
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $info->filename,
                $this->asciiFallback($info->filename),
            ),
            'Content-Length' => (string) strlen($bytes),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function sync(Request $request, int $id, AccountSynchronizer $synchronizer): JsonResponse
    {
        $account = MailAccount::query()->where('user_id', $request->user()->id)->findOrFail($id);

        $result = $synchronizer->sync($account);
        $account->refresh();

        $payload = [
            'last_synced_at' => $account->last_synced_at?->toIso8601String(),
            'last_error' => $account->last_error,
        ];

        return match ($result) {
            SyncResult::Synced => response()->json($payload),
            SyncResult::Busy => response()->json(['message' => 'Ya hay una sincronización en curso.'] + $payload, 409),
            SyncResult::Failed => response()->json(['message' => $account->last_error ?? 'No se pudo sincronizar.'] + $payload, 502),
        };
    }

    // ---------------------------------------------------------------------

    /** @return \Illuminate\Database\Eloquent\Builder<MailAccount> */
    private function accountIds(Request $request)
    {
        return MailAccount::query()->where('user_id', $request->user()->id)->select('id');
    }

    private function ownedMessage(Request $request, int $id): MailMessage
    {
        return MailMessage::query()
            ->whereIn('mail_account_id', $this->accountIds($request))
            ->with(['account', 'folder'])
            ->findOrFail($id);
    }

    private function detail(MailMessage $row, MessageContent $content, bool $allowImages): array
    {
        $cid = [];
        $attachments = [];

        foreach ($content->attachments as $info) {
            $url = route('mail.api.messages.attachments.show', ['id' => $row->id, 'index' => $info->index], false);

            if ($info->contentId) {
                $cid[trim($info->contentId, '<>')] = $url;
            }

            $attachments[] = [
                'index' => $info->index,
                'filename' => $info->filename,
                'content_type' => $info->contentType,
                'size' => $info->size,
                'inline' => $info->inline,
                'url' => $url,
            ];
        }

        $cleaned = $content->html !== null && trim($content->html) !== ''
            ? $this->cleaner->clean($content->html, $allowImages, $cid)
            : null;

        if ($row->snippet === null || $row->snippet === '') {
            $row->forceFill(['snippet' => Snippet::from($content->text, $content->html)])->save();
        }

        return [
            'id' => $row->id,
            'account_id' => $row->mail_account_id,
            'folder_id' => $row->mail_folder_id,
            'message_id' => $row->message_id,
            'subject' => $row->subject,
            'from' => $row->from_email ? ['email' => $row->from_email, 'name' => (string) $row->from_name] : null,
            'to' => $row->to ?? [],
            'cc' => $row->cc ?? [],
            'reply_to' => $content->replyTo?->toArray(),
            'date' => $row->date?->toIso8601String(),
            'is_seen' => $row->is_seen,
            'is_flagged' => $row->is_flagged,
            'html' => $cleaned?->html,
            'text' => $content->text,
            'remote_images_blocked' => $cleaned?->remoteImagesBlocked ?? false,
            'attachments' => $attachments,
        ];
    }

    private function asciiFallback(string $filename): string
    {
        $ascii = preg_replace('/[^\x20-\x7e]/', '_', $filename) ?? 'adjunto';

        return str_replace(['%', '/', '\\'], '_', $ascii) ?: 'adjunto';
    }
}
