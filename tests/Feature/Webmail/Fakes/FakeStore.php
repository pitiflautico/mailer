<?php

namespace Tests\Feature\Webmail\Fakes;

use App\Webmail\Contracts\MailStore;
use App\Webmail\Data\FolderInfo;
use App\Webmail\Data\FolderStatus;
use App\Webmail\Data\MessageContent;
use App\Webmail\Exceptions\ConnectionFailed;

/** In-memory MailStore that records every write call. */
class FakeStore implements MailStore
{
    /** @var list<array{0: string, 1: array}> */
    public array $calls = [];

    /** @var list<FolderInfo> */
    public array $remoteFolders = [];

    /** @var array<string, MessageContent> "folder:uid" => content */
    public array $contents = [];

    /** @var array<string, string> "folder:uid:index" => bytes */
    public array $attachments = [];

    public ?int $appendUid = 500;

    /** @var list<string> method names that throw ConnectionFailed */
    public array $failOn = [];

    private function record(string $method, array $args): void
    {
        $this->calls[] = [$method, $args];
        if (in_array($method, $this->failOn, true)) {
            throw ConnectionFailed::because("fallo simulado en {$method}");
        }
    }

    /** @return list<array> arguments of every call to $method */
    public function callsTo(string $method): array
    {
        return array_values(array_map(fn ($c) => $c[1], array_filter($this->calls, fn ($c) => $c[0] === $method)));
    }

    public function testConnection(): void {}

    public function folders(): array
    {
        return $this->remoteFolders;
    }

    public function folderStatus(string $folder): FolderStatus
    {
        return new FolderStatus(0, 0, 1, 1);
    }

    public function createFolder(string $path): void
    {
        $this->record('createFolder', [$path]);
    }

    public function renameFolder(string $from, string $to): void
    {
        $this->record('renameFolder', [$from, $to]);
    }

    public function deleteFolder(string $path): void
    {
        $this->record('deleteFolder', [$path]);
    }

    public function summariesAfter(string $folder, int $afterUid, int $limit): array
    {
        return [];
    }

    public function flags(string $folder, int $fromUid, int $toUid): array
    {
        return [];
    }

    public function message(string $folder, int $uid): ?MessageContent
    {
        return $this->contents["{$folder}:{$uid}"] ?? null;
    }

    public function attachment(string $folder, int $uid, int $index): ?string
    {
        return $this->attachments["{$folder}:{$uid}:{$index}"] ?? null;
    }

    public function addFlags(string $folder, array $uids, array $flags): void
    {
        $this->record('addFlags', [$folder, $uids, $flags]);
    }

    public function removeFlags(string $folder, array $uids, array $flags): void
    {
        $this->record('removeFlags', [$folder, $uids, $flags]);
    }

    public function move(string $folder, array $uids, string $target): void
    {
        $this->record('move', [$folder, $uids, $target]);
    }

    public function copy(string $folder, array $uids, string $target): void
    {
        $this->record('copy', [$folder, $uids, $target]);
    }

    public function expunge(string $folder, array $uids): void
    {
        $this->record('expunge', [$folder, $uids]);
    }

    public function append(string $folder, string $rawMessage, array $flags = []): ?int
    {
        $this->record('append', [$folder, $rawMessage, $flags]);

        return $this->appendUid;
    }
}
