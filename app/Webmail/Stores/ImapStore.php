<?php

namespace App\Webmail\Stores;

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
use DirectoryTree\ImapEngine\Address as ImapAddress;
use DirectoryTree\ImapEngine\Exceptions\Exception as ImapException;
use DirectoryTree\ImapEngine\Exceptions\RuntimeException as ImapRuntimeException;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\MessageInterface;
use Throwable;

class ImapStore implements MailStore
{
    private ?Mailbox $mailbox = null;

    public function __construct(private readonly array $config) {}

    public function __destruct()
    {
        try {
            $this->mailbox?->disconnect();
        } catch (Throwable) {
            // Closing a dead socket is not worth surfacing.
        }
    }

    public function testConnection(): void
    {
        $this->guarded(function () {
            $mailbox = $this->connect();
            $mailbox->disconnect();
            $this->mailbox = null;
        });
    }

    public function folders(): array
    {
        return $this->guarded(function () {
            $folders = [];

            foreach ($this->connect()->folders()->get() as $folder) {
                $folders[] = $this->toFolderInfo($folder);
            }

            return $folders;
        });
    }

    public function folderStatus(string $folder): FolderStatus
    {
        return $this->guarded(function () use ($folder) {
            $status = $this->folder($folder)->status();

            return new FolderStatus(
                messages: (int) ($status['MESSAGES'] ?? 0),
                unseen: (int) ($status['UNSEEN'] ?? 0),
                uidNext: (int) ($status['UIDNEXT'] ?? 0),
                uidValidity: (int) ($status['UIDVALIDITY'] ?? 0),
            );
        });
    }

    public function summariesAfter(string $folder, int $afterUid, int $limit): array
    {
        return $this->guarded(function () use ($folder, $afterUid, $limit) {
            $messages = $this->folder($folder)->messages()
                ->uid($afterUid + 1, INF)
                ->withHeaders()
                ->withFlags()
                ->withSize()
                ->withBodyStructure()
                ->oldest()
                ->limit($limit)
                ->get();

            $summaries = [];

            foreach ($messages as $message) {
                // "UID n:*" always returns the last message even when n > max UID.
                if ($message->uid() > $afterUid) {
                    $summaries[] = $this->toSummary($message);
                }
            }

            return $summaries;
        });
    }

    public function message(string $folder, int $uid): ?MessageContent
    {
        return $this->guarded(function () use ($folder, $uid) {
            $message = $this->folder($folder)->messages()
                ->withHeaders()
                ->withFlags()
                ->withSize()
                ->withBody()
                ->withBodyStructure()
                ->find($uid);

            if (! $message) {
                return null;
            }

            $attachments = [];
            foreach ($message->attachments() as $index => $attachment) {
                $attachments[] = new AttachmentInfo(
                    index: $index,
                    filename: $attachment->filename() ?? 'adjunto-'.($index + 1),
                    contentType: $attachment->contentType(),
                    size: strlen($attachment->contents()),
                    contentId: $attachment->contentId(),
                    inline: $attachment->contentDisposition() === 'inline',
                );
            }

            return new MessageContent(
                summary: $this->toSummary($message),
                html: $message->html(),
                text: $message->text(),
                attachments: $attachments,
                replyTo: $this->toAddress($message->replyTo()),
            );
        });
    }

    public function createFolder(string $path): void
    {
        $this->guarded(fn () => $this->connect()->folders()->create($path));
    }

    public function renameFolder(string $from, string $to): void
    {
        $this->guarded(fn () => $this->folder($from)->move($to));
    }

    public function deleteFolder(string $path): void
    {
        $this->guarded(fn () => $this->folder($path)->delete());
    }

    public function flags(string $folder, int $fromUid, int $toUid): array
    {
        if ($toUid < $fromUid) {
            return [];
        }

        return $this->guarded(function () use ($folder, $fromUid, $toUid) {
            $messages = $this->folder($folder)->messages()
                ->uid($fromUid, $toUid)
                ->withFlags()
                ->withoutHeaders()
                ->withoutBody()
                ->get();

            $flags = [];
            foreach ($messages as $message) {
                $flags[$message->uid()] = array_values($message->flags());
            }

            return $flags;
        });
    }

    public function attachment(string $folder, int $uid, int $index): ?string
    {
        return $this->guarded(function () use ($folder, $uid, $index) {
            $message = $this->folder($folder)->messages()->withHeaders()->withBody()->find($uid);

            return ($message?->attachments()[$index] ?? null)?->contents();
        });
    }

    public function addFlags(string $folder, array $uids, array $flags): void
    {
        $this->store($folder, $uids, $flags, '+');
    }

    public function removeFlags(string $folder, array $uids, array $flags): void
    {
        $this->store($folder, $uids, $flags, '-');
    }

    public function move(string $folder, array $uids, string $target): void
    {
        if ($uids === []) {
            return;
        }

        $this->guarded(function () use ($folder, $uids, $target) {
            $this->selected($folder);
            $this->connect()->connection()->move($target, $uids);
        });
    }

    public function copy(string $folder, array $uids, string $target): void
    {
        if ($uids === []) {
            return;
        }

        $this->guarded(function () use ($folder, $uids, $target) {
            $this->selected($folder);
            $this->connect()->connection()->copy($target, $uids);
        });
    }

    public function expunge(string $folder, array $uids): void
    {
        if ($uids === []) {
            return;
        }

        $this->guarded(function () use ($folder, $uids) {
            $selected = $this->selected($folder);
            $this->connect()->connection()->store(['\\Deleted'], $uids, mode: '+');
            $selected->expunge();
        });
    }

    public function append(string $folder, string $rawMessage, array $flags = []): ?int
    {
        return $this->guarded(function () use ($folder, $rawMessage, $flags) {
            $response = $this->connect()->connection()->append(
                $this->folder($folder)->path(), $rawMessage, $flags ?: null,
            );

            // "OK [APPENDUID <uidvalidity> <uid>]" only exists with UIDPLUS.
            if (preg_match('/APPENDUID \d+ (\d+)/', (string) $response, $m)) {
                return (int) $m[1];
            }

            return null;
        });
    }

    /**
     * @param  list<int>  $uids
     * @param  list<string>  $flags
     */
    private function store(string $folder, array $uids, array $flags, string $mode): void
    {
        if ($uids === [] || $flags === []) {
            return;
        }

        $this->guarded(function () use ($folder, $uids, $flags, $mode) {
            $this->selected($folder);
            $this->connect()->connection()->store($flags, $uids, mode: $mode);
        });
    }

    private function selected(string $path): FolderInterface
    {
        $folder = $this->folder($path);
        $folder->select(true);

        return $folder;
    }

    private function connect(): Mailbox
    {
        if ($this->mailbox === null) {
            $mailbox = new Mailbox($this->config);
            $mailbox->connect();
            $this->mailbox = $mailbox;
        }

        return $this->mailbox;
    }

    private function folder(string $path): FolderInterface
    {
        $folder = $this->connect()->folders()->find($path);

        if ($folder === null) {
            throw ConnectionFailed::because("La carpeta {$path} no existe en el servidor.");
        }

        return $folder;
    }

    private function toFolderInfo(FolderInterface $folder): FolderInfo
    {
        $role = null;
        foreach ($folder->flags() as $flag) {
            $role ??= FolderRole::fromSpecialUse($flag);
        }

        if (strcasecmp($folder->path(), 'INBOX') === 0) {
            $role = FolderRole::Inbox;
        }

        return new FolderInfo(
            path: $folder->path(),
            name: $folder->name(),
            delimiter: $folder->delimiter(),
            role: $role ?? FolderRole::guessFromName($folder->name()),
            flags: array_values($folder->flags()),
        );
    }

    private function toSummary(MessageInterface $message): MessageSummary
    {
        $structure = $message->bodyStructure();
        $references = preg_split('/\s+/', trim((string) $message->header('References')?->getRawValue())) ?: [];
        $references = array_values(array_filter(array_map(self::normalizeMessageId(...), $references)));

        return new MessageSummary(
            uid: $message->uid(),
            messageId: self::normalizeMessageId($message->messageId()),
            inReplyTo: self::normalizeMessageId($message->inReplyTo()[0] ?? null),
            references: $references,
            subject: (string) $message->subject(),
            from: $this->toAddress($message->from()),
            to: array_values(array_filter(array_map($this->toAddress(...), $message->to()))),
            cc: array_values(array_filter(array_map($this->toAddress(...), $message->cc()))),
            date: $message->date() ? CarbonImmutable::instance($message->date()) : null,
            flags: array_values($message->flags()),
            size: (int) $message->size(),
            hasAttachments: $structure?->hasAttachments() ?? false,
        );
    }

    /** Message-IDs are stored without angle brackets so threading compares like with like. */
    public static function normalizeMessageId(?string $id): ?string
    {
        $id = trim((string) $id, " \t\r\n<>");

        return $id === '' ? null : $id;
    }

    private function toAddress(?ImapAddress $address): ?Address
    {
        if ($address === null || $address->email() === '') {
            return null;
        }

        return new Address($address->email(), $address->name());
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function guarded(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (ConnectionFailed $e) {
            throw $e;
        } catch (ImapException|ImapRuntimeException $e) {
            throw ConnectionFailed::because($this->describe($e), $e);
        }
    }

    private function describe(ImapException|ImapRuntimeException $e): string
    {
        $message = $e->getMessage();

        if (stripos($message, 'auth') !== false || stripos($message, 'login') !== false) {
            return 'El servidor IMAP rechazó el usuario o la contraseña.';
        }

        return 'Error IMAP: '.$message;
    }
}
