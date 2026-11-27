<?php

namespace App\Webmail\Compose;

use App\Models\MailFolder;
use App\Models\MailMessage;
use App\Webmail\Actions\ApiException;
use App\Webmail\Actions\FolderResolver;
use App\Webmail\Data\FolderRole;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\MailConnector;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Mime\Email;

/**
 * Drafts live on the server in the "drafts" folder (visible from any client).
 * Updating a draft = append the new version, then expunge the old one: IMAP
 * has no in-place edit, and appending first means a failure never loses text.
 */
class DraftService
{
    public function __construct(
        private readonly MailConnector $connector,
        private readonly MessageBuilder $builder,
        private readonly FolderResolver $folders,
    ) {}

    /**
     * @return array{id: int|null, uid: int|null, folder_id: int, warning: string|null}
     */
    public function save(ComposeData $data): array
    {
        $account = $data->account;
        $previous = $data->draftId !== null ? $this->findDraft($account->user_id, $data->draftId) : null;
        if ($previous && $previous->mail_account_id !== $account->id) {
            throw ApiException::rejected('El borrador pertenece a otra cuenta.');
        }

        $email = $this->builder->build($data);

        try {
            $store = $this->connector->store($account);
            $folder = $this->folders->ensure($account, $store, FolderRole::Drafts);
            $raw = $email->toString();
            $uid = $store->append($folder->path, $raw, ['\\Draft', '\\Seen']);
        } catch (ConnectionFailed $e) {
            throw ApiException::remote($e);
        }

        $warning = null;
        if ($previous) {
            try {
                $store->expunge($previous->folder->path, [(int) $previous->uid]);
                $this->forget($previous);
            } catch (ConnectionFailed $e) {
                $warning = 'El borrador se guardó, pero no se pudo eliminar la versión anterior.';
            }
        }

        $row = $uid !== null ? $this->remember($folder, $uid, $email, $raw, $data) : null;

        return ['id' => $row?->id, 'uid' => $uid, 'folder_id' => $folder->id, 'warning' => $warning];
    }

    public function delete(int $userId, int $id): void
    {
        $draft = $this->findDraft($userId, $id) ?? abort(404, 'Borrador no encontrado.');
        $this->deleteDraft($draft);
    }

    /** Used after sending: a draft that is already gone is not an error. */
    public function deleteById(int $userId, int $id): void
    {
        if ($draft = $this->findDraft($userId, $id)) {
            $this->deleteDraft($draft);
        }
    }

    private function deleteDraft(MailMessage $draft): void
    {
        try {
            $this->connector->store($draft->account)->expunge($draft->folder->path, [(int) $draft->uid]);
        } catch (ConnectionFailed $e) {
            throw ApiException::remote($e);
        }

        $this->forget($draft);
    }

    private function findDraft(int $userId, int $id): ?MailMessage
    {
        return MailMessage::with(['account', 'folder'])
            ->whereHas('account', fn ($q) => $q->where('user_id', $userId))
            ->whereHas('folder', fn ($q) => $q->where('role', FolderRole::Drafts->value))
            ->find($id);
    }

    private function forget(MailMessage $draft): void
    {
        DB::transaction(function () use ($draft) {
            $folder = MailFolder::find($draft->mail_folder_id);
            $draft->delete();
            $folder?->update(['total_count' => max(0, $folder->total_count - 1)]);
        });
    }

    private function remember(MailFolder $folder, int $uid, Email $email, string $raw, ComposeData $data): MailMessage
    {
        $messageId = trim($email->getHeaders()->get('Message-ID')?->getBodyAsString() ?? '', '<>');
        $text = HtmlText::toText($data->html);

        return DB::transaction(function () use ($folder, $uid, $email, $raw, $data, $messageId, $text) {
            $row = new MailMessage;
            $row->forceFill([
                'mail_account_id' => $folder->mail_account_id,
                'mail_folder_id' => $folder->id,
                'uid' => $uid,
                'message_id' => $messageId ?: null,
                'in_reply_to' => $data->isReply() ? $data->source->message_id : null,
                'references' => $data->isReply()
                    ? array_values(array_unique([...($data->source->references ?? []), ...array_filter([$data->source->message_id])]))
                    : [],
                'thread_key' => $data->isReply() ? $data->source->thread_key : ($messageId ?: "uid:{$folder->id}:{$uid}"),
                'subject' => (string) $email->getSubject(),
                'from_email' => $data->account->email,
                'from_name' => $data->account->name,
                'to' => $this->addressList($email->getTo()),
                'cc' => $this->addressList($email->getCc()),
                'date' => now(),
                'flags' => ['\\Draft', '\\Seen'],
                'is_seen' => true,
                'is_draft' => true,
                'has_attachments' => count($email->getAttachments()) > 0,
                'size' => strlen($raw),
                'snippet' => mb_substr(preg_replace('/\s+/', ' ', $text) ?? '', 0, 200),
            ])->save();

            $folder->increment('total_count'); // atomic: $folder may be stale after forget()

            return $row;
        });
    }

    /** @param array<\Symfony\Component\Mime\Address> $addresses */
    private function addressList(array $addresses): array
    {
        return array_map(fn ($a) => ['email' => $a->getAddress(), 'name' => $a->getName()], $addresses);
    }
}
