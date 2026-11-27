<?php

namespace Tests\Support;

use App\Webmail\Contracts\MailStore;
use App\Webmail\Data\Address;
use App\Webmail\Data\AttachmentInfo;
use App\Webmail\Data\FolderInfo;
use App\Webmail\Data\FolderRole;
use App\Webmail\Data\FolderStatus;
use App\Webmail\Data\MessageContent;
use App\Webmail\Data\MessageSummary;
use App\Webmail\Exceptions\ConnectionFailed;
use Carbon\CarbonImmutable;

/** In-memory implementation of the whole MailStore contract, with test helpers. */
class FakeMailStore implements MailStore
{
    /** @var array<string, array{info: FolderInfo, validity: int, next: int, messages: array<int, array{summary: MessageSummary, html: ?string, text: ?string, attachments: list<AttachmentInfo>, blobs: list<string>}>}> */
    public array $folders = [];

    /** Remote calls made, for asserting how the engine talks to the server. */
    public array $calls = [];

    public ?ConnectionFailed $failure = null;

    /** @var array<string, ConnectionFailed> */
    public array $folderFailures = [];

    public function __construct()
    {
        $this->addFolder('INBOX', FolderRole::Inbox);
    }

    // ---- Test helpers ----------------------------------------------------

    public function addFolder(string $path, ?FolderRole $role = null, array $flags = []): void
    {
        $this->folders[$path] = [
            'info' => new FolderInfo($path, basename($path), '/', $role, $flags),
            'validity' => 1000 + count($this->folders),
            'next' => 1,
            'messages' => [],
        ];
    }

    /**
     * @param  list<string>  $references
     * @param  list<string>  $flags
     * @param  list<AttachmentInfo>  $attachments
     * @param  list<string>  $blobs  attachment bytes, by index
     * @return int the new UID
     */
    public function deliver(
        string $folder,
        string $subject = 'Hola',
        ?string $messageId = null,
        ?string $inReplyTo = null,
        array $references = [],
        array $flags = [],
        ?string $from = 'luis@example.com',
        ?CarbonImmutable $date = null,
        ?string $text = 'Cuerpo del mensaje',
        ?string $html = null,
        array $attachments = [],
        array $blobs = [],
        int $size = 1200,
    ): int {
        $uid = $this->folders[$folder]['next']++;

        $summary = new MessageSummary(
            uid: $uid,
            messageId: $messageId === '' ? null : $messageId ?? "m{$uid}-".md5($folder.$subject.$uid).'@example.com',
            inReplyTo: $inReplyTo,
            references: $references,
            subject: $subject,
            from: $from ? new Address($from, 'Luis') : null,
            to: [new Address('ana@local.test', 'Ana')],
            cc: [],
            date: $date ?? CarbonImmutable::parse('2026-11-27 10:00:00')->addMinutes($uid),
            flags: $flags,
            size: $size,
            hasAttachments: $attachments !== [],
        );

        $this->folders[$folder]['messages'][$uid] = compact('summary', 'html', 'text', 'attachments', 'blobs');

        return $uid;
    }

    /** @param list<string> $flags */
    public function setFlags(string $folder, int $uid, array $flags): void
    {
        $s = $this->folders[$folder]['messages'][$uid]['summary'];
        $this->folders[$folder]['messages'][$uid]['summary'] = new MessageSummary(
            $s->uid, $s->messageId, $s->inReplyTo, $s->references, $s->subject, $s->from,
            $s->to, $s->cc, $s->date, $flags, $s->size, $s->hasAttachments,
        );
    }

    public function removeRemotely(string $folder, int $uid): void
    {
        unset($this->folders[$folder]['messages'][$uid]);
    }

    /** Simulates the server recreating a mailbox: new UIDVALIDITY, UIDs restart. */
    public function changeUidValidity(string $folder): void
    {
        $this->folders[$folder]['validity'] += 500;
        $this->folders[$folder]['messages'] = [];
        $this->folders[$folder]['next'] = 1;
    }

    public function callsTo(string $method): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c[0] === $method));
    }

    // ---- MailStore -------------------------------------------------------

    public function testConnection(): void
    {
        $this->guard();
    }

    public function folders(): array
    {
        $this->record('folders');
        $this->guard();

        return array_values(array_map(fn ($f) => $f['info'], $this->folders));
    }

    public function folderStatus(string $folder): FolderStatus
    {
        $this->record('folderStatus', $folder);
        $f = $this->folder($folder);
        $unseen = count(array_filter($f['messages'], fn ($m) => ! $m['summary']->isSeen()));

        return new FolderStatus(count($f['messages']), $unseen, $f['next'], $f['validity']);
    }

    public function createFolder(string $path): void
    {
        $this->guard();
        $this->addFolder($path);
    }

    public function renameFolder(string $from, string $to): void
    {
        $this->guard();
        $entry = $this->folders[$from];
        unset($this->folders[$from]);
        $entry['info'] = new FolderInfo($to, basename($to), '/', $entry['info']->role, $entry['info']->flags);
        $this->folders[$to] = $entry;
    }

    public function deleteFolder(string $path): void
    {
        $this->guard();
        unset($this->folders[$path]);
    }

    public function summariesAfter(string $folder, int $afterUid, int $limit): array
    {
        $this->record('summariesAfter', $folder, $afterUid, $limit);
        $messages = $this->folder($folder)['messages'];
        ksort($messages);

        $out = [];
        foreach ($messages as $uid => $m) {
            if ($uid > $afterUid) {
                $out[] = $m['summary'];
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    public function flags(string $folder, int $fromUid, int $toUid): array
    {
        $this->record('flags', $folder, $fromUid, $toUid);
        $out = [];
        foreach ($this->folder($folder)['messages'] as $uid => $m) {
            if ($uid >= $fromUid && $uid <= $toUid) {
                $out[$uid] = $m['summary']->flags;
            }
        }

        return $out;
    }

    public function message(string $folder, int $uid): ?MessageContent
    {
        $this->record('message', $folder, $uid);
        $m = $this->folder($folder)['messages'][$uid] ?? null;

        return $m ? new MessageContent($m['summary'], $m['html'], $m['text'], $m['attachments'], null) : null;
    }

    public function attachment(string $folder, int $uid, int $index): ?string
    {
        $this->record('attachment', $folder, $uid, $index);

        return $this->folder($folder)['messages'][$uid]['blobs'][$index] ?? null;
    }

    public function addFlags(string $folder, array $uids, array $flags): void
    {
        foreach ($uids as $uid) {
            $current = $this->folder($folder)['messages'][$uid]['summary']->flags ?? [];
            $this->setFlags($folder, $uid, array_values(array_unique([...$current, ...$flags])));
        }
    }

    public function removeFlags(string $folder, array $uids, array $flags): void
    {
        foreach ($uids as $uid) {
            $current = $this->folder($folder)['messages'][$uid]['summary']->flags ?? [];
            $this->setFlags($folder, $uid, array_values(array_diff($current, $flags)));
        }
    }

    public function move(string $folder, array $uids, string $target): void
    {
        foreach ($uids as $uid) {
            $m = $this->folder($folder)['messages'][$uid];
            $this->removeRemotely($folder, $uid);
            $this->folders[$target]['messages'][$this->folders[$target]['next']++] = $m;
        }
    }

    public function copy(string $folder, array $uids, string $target): void
    {
        foreach ($uids as $uid) {
            $this->folders[$target]['messages'][$this->folders[$target]['next']++] = $this->folder($folder)['messages'][$uid];
        }
    }

    public function expunge(string $folder, array $uids): void
    {
        foreach ($uids as $uid) {
            $this->removeRemotely($folder, $uid);
        }
    }

    public function append(string $folder, string $rawMessage, array $flags = []): ?int
    {
        return $this->deliver($folder, flags: $flags);
    }

    // ---- Internals -------------------------------------------------------

    private function guard(): void
    {
        if ($this->failure) {
            throw $this->failure;
        }
    }

    private function record(string $method, mixed ...$args): void
    {
        $this->calls[] = [$method, ...$args];
    }

    private function folder(string $path): array
    {
        $this->guard();

        if (isset($this->folderFailures[$path])) {
            throw $this->folderFailures[$path];
        }

        return $this->folders[$path]
            ?? throw ConnectionFailed::because("La carpeta {$path} no existe en el servidor.");
    }
}
