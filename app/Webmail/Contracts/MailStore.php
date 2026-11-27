<?php

namespace App\Webmail\Contracts;

use App\Webmail\Data\FolderInfo;
use App\Webmail\Data\FolderStatus;
use App\Webmail\Data\MessageContent;
use App\Webmail\Data\MessageSummary;

/**
 * A remote mail store (IMAP today). The remote server is the source of truth;
 * the webmail only caches. Implementations must throw
 * App\Webmail\Exceptions\ConnectionFailed for any transport/auth problem.
 *
 * Labels are folders: "apply label" = copy, "move to" = move. This works on
 * every IMAP server and shows up in other clients (Thunderbird, phones).
 */
interface MailStore
{
    /** Opens and authenticates a connection, then closes it. */
    public function testConnection(): void;

    // ---- Folders ---------------------------------------------------------

    /** @return list<FolderInfo> */
    public function folders(): array;

    public function folderStatus(string $folder): FolderStatus;

    public function createFolder(string $path): void;

    public function renameFolder(string $from, string $to): void;

    public function deleteFolder(string $path): void;

    // ---- Reading ---------------------------------------------------------

    /**
     * Headers of messages whose UID is greater than $afterUid, oldest first.
     *
     * @return list<MessageSummary>
     */
    public function summariesAfter(string $folder, int $afterUid, int $limit): array;

    /**
     * Current flags of every message with UID in [$fromUid, $toUid].
     * Messages absent from the result were expunged on the server.
     *
     * @return array<int, list<string>> uid => flags
     */
    public function flags(string $folder, int $fromUid, int $toUid): array;

    public function message(string $folder, int $uid): ?MessageContent;

    /** Decoded bytes of one attachment, by its index in MessageContent::$attachments. */
    public function attachment(string $folder, int $uid, int $index): ?string;

    // ---- Writing ---------------------------------------------------------

    /**
     * @param  list<int>  $uids
     * @param  list<string>  $flags  e.g. ['\\Seen'], ['\\Flagged']
     */
    public function addFlags(string $folder, array $uids, array $flags): void;

    /**
     * @param  list<int>  $uids
     * @param  list<string>  $flags
     */
    public function removeFlags(string $folder, array $uids, array $flags): void;

    /** @param list<int> $uids */
    public function move(string $folder, array $uids, string $target): void;

    /** @param list<int> $uids */
    public function copy(string $folder, array $uids, string $target): void;

    /**
     * Permanently removes messages (\Deleted + expunge). Moving to Trash is a
     * move(); this is "delete forever". Note: a plain EXPUNGE also removes any
     * other message in the folder that another client already marked \Deleted.
     *
     * @param  list<int>  $uids
     */
    public function expunge(string $folder, array $uids): void;

    /**
     * Stores a raw RFC 822 message (Sent copies, drafts).
     *
     * @param  list<string>  $flags
     * @return int|null UID of the stored message when the server reports it (UIDPLUS)
     */
    public function append(string $folder, string $rawMessage, array $flags = []): ?int;
}
