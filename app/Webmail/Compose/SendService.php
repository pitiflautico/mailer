<?php

namespace App\Webmail\Compose;

use App\Models\Mailbox;
use App\Models\MailMessage;
use App\Webmail\Actions\ApiException;
use App\Webmail\Actions\FolderResolver;
use App\Webmail\Contracts\MailStore;
use App\Webmail\Data\FolderRole;
use App\Webmail\Data\MessageContent;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\MailConnector;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends a message and then does the bookkeeping that Gmail users expect:
 * copy in "Sent", \Answered on the original, draft removed.
 *
 * Order matters: nothing is stored unless the transport accepted the message
 * (a failed send leaves no trace). Once it went out, later failures only
 * produce a warning, because the mail is already gone.
 */
class SendService
{
    public function __construct(
        private readonly MailConnector $connector,
        private readonly MessageBuilder $builder,
        private readonly FolderResolver $folders,
        private readonly DraftService $drafts,
        private readonly LocalCopy $copies,
    ) {}

    /** @return array{message_id: string, warning: string|null} */
    public function send(ComposeData $data): array
    {
        $account = $data->account;
        $mailbox = $this->localMailbox($account->email);

        // Only accounts that are mailboxes of THIS server are subject to its daily limits.
        if ($mailbox && (! $mailbox->is_active || ! $mailbox->can_send)) {
            throw new ApiException('Este buzón no tiene permiso para enviar ("Puede Enviar" está desactivado en el panel).', 403);
        }

        if ($mailbox && ! $mailbox->canSendEmail()) {
            throw new ApiException('Has alcanzado el límite diario de envíos de este buzón.', 429);
        }

        $original = null;
        $forwarded = [];
        if ($data->isReply() || $data->isForward()) {
            try {
                $store = $this->connector->store($account);
                $original = $this->original($store, $data->source);
                if ($data->isForward()) {
                    $forwarded = $this->originalAttachments($store, $data->source, $original);
                }
            } catch (ConnectionFailed $e) {
                throw ApiException::remote($e);
            }
        }

        $email = $this->builder->build($data, $original, $forwarded);

        if ($email->getTo() === [] && $email->getCc() === [] && $email->getBcc() === []) {
            throw ApiException::rejected('Añade al menos un destinatario.');
        }

        try {
            // The transport's return value can be a provider queue id (SMTP "250 queued as ...");
            // the Message-ID we report and store is the one in the headers we built.
            $this->connector->sender($account)->send($email);
            $messageId = $email->getHeaders()->get('Message-ID')->getBodyAsString();
        } catch (ConnectionFailed $e) {
            throw ApiException::remote($e);
        }

        $mailbox?->incrementSendCount();

        $warnings = [];
        $raw = $email->toString();

        try {
            $store ??= $this->connector->store($account);
            $sent = $this->folders->ensure($account, $store, FolderRole::Sent);
            $uid = $store->append($sent->path, $raw, ['\\Seen']);
            // Show it in "Sent" right away (servers without UIDPLUS: next sync).
            if ($uid !== null) {
                $this->copies->remember($sent, $uid, $email, $raw, $data, ['\\Seen']);
            }
        } catch (Throwable $e) {
            $warnings[] = 'El mensaje se envió, pero no se pudo guardar una copia en Enviados.';
            $this->logWarning('append to Sent', $e);
        }

        if ($data->isReply()) {
            try {
                $store ??= $this->connector->store($account);
                $store->addFlags($data->source->folder->path, [(int) $data->source->uid], ['\\Answered']);
                $data->source->forceFill([
                    'is_answered' => true,
                    'flags' => $this->withFlag($data->source->flags ?? [], '\\Answered'),
                ])->save();
            } catch (Throwable $e) {
                $warnings[] = 'No se pudo marcar el mensaje original como respondido.';
                $this->logWarning('mark answered', $e);
            }
        }

        if ($data->draftId !== null) {
            try {
                $this->drafts->deleteById($data->account->user_id, $data->draftId);
            } catch (Throwable $e) {
                $warnings[] = 'El mensaje se envió, pero no se pudo eliminar el borrador.';
                $this->logWarning('delete draft', $e);
            }
        }

        return [
            'message_id' => trim($messageId, '<>'),
            'warning' => $warnings === [] ? null : implode(' ', $warnings),
        ];
    }

    private function original(MailStore $store, MailMessage $source): MessageContent
    {
        return $store->message($source->folder->path, (int) $source->uid)
            ?? throw ApiException::rejected('El mensaje original ya no existe en el servidor.');
    }

    /** @return list<array{name: string, type: string, data: string}> */
    private function originalAttachments(MailStore $store, MailMessage $source, MessageContent $original): array
    {
        $out = [];
        foreach ($original->attachments as $info) {
            $data = $store->attachment($source->folder->path, (int) $source->uid, $info->index);
            if ($data !== null) {
                $out[] = ['name' => $info->filename, 'type' => $info->contentType, 'data' => $data];
            }
        }

        return $out;
    }

    private function localMailbox(string $email): ?Mailbox
    {
        return Mailbox::whereRaw('lower(email) = ?', [strtolower($email)])->first();
    }

    /** @param list<string> $flags @return list<string> */
    private function withFlag(array $flags, string $flag): array
    {
        return in_array(strtolower($flag), array_map('strtolower', $flags), true) ? $flags : [...$flags, $flag];
    }

    private function logWarning(string $step, Throwable $e): void
    {
        Log::warning("webmail send: {$step} failed after delivery", ['error' => $e->getMessage()]);
    }
}
