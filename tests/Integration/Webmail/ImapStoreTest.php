<?php

namespace Tests\Integration\Webmail;

use App\Webmail\Data\FolderRole;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\Stores\ImapStore;
use DirectoryTree\ImapEngine\Mailbox;
use Tests\TestCase;

/** Runs against the dev Dovecot from docker-compose; skipped when it is down. */
class ImapStoreTest extends TestCase
{
    use DevServers;

    private string $user;

    protected function setUp(): void
    {
        parent::setUp();
        $config = $this->imapConfig();
        $this->requireServer($config['host'], $config['port']);
        $this->user = $this->freshUser();
    }

    private function reader(?array $override = null): ImapStore
    {
        return new ImapStore($override ?? $this->imapConfig($this->user));
    }

    private function append(string $raw, array $flags = []): void
    {
        $mailbox = new Mailbox($this->imapConfig($this->user));
        $mailbox->inbox()->messages()->append($raw, $flags ?: null);
        $mailbox->disconnect();
    }

    private function raw(string $subject, string $body = 'Hola', array $extraHeaders = []): string
    {
        $headers = array_merge([
            'From' => 'Luis Pérez <luis@example.com>',
            'To' => 'Ana <ana@local.test>',
            'Subject' => $subject,
            'Date' => 'Fri, 27 Nov 2026 10:00:00 +0100',
            'Message-ID' => '<'.bin2hex(random_bytes(6)).'@example.com>',
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=utf-8',
        ], $extraHeaders);

        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "{$k}: {$v}";
        }

        return implode("\r\n", $lines)."\r\n\r\n".$body."\r\n";
    }

    public function test_valid_credentials_connect(): void
    {
        $this->reader()->testConnection();
        $this->addToAssertionCount(1);
    }

    public function test_wrong_password_raises_connection_failed(): void
    {
        $this->expectException(ConnectionFailed::class);
        $this->reader([...$this->imapConfig($this->user), 'password' => 'wrong'])->testConnection();
    }

    public function test_lists_folders_with_inbox_role(): void
    {
        $folders = $this->reader()->folders();

        $inbox = collect($folders)->firstWhere('path', 'INBOX');
        $this->assertNotNull($inbox);
        $this->assertSame(FolderRole::Inbox, $inbox->role);
    }

    public function test_status_and_incremental_summaries(): void
    {
        $this->append($this->raw('Primero'));
        $this->append($this->raw('Segundo'), ['\\Seen', '\\Flagged']);
        $this->append($this->raw('Tercero', 'x', ['In-Reply-To' => '<abc@example.com>', 'References' => '<root@example.com> <abc@example.com>']));

        $reader = $this->reader();
        $status = $reader->folderStatus('INBOX');
        $this->assertSame(3, $status->messages);
        $this->assertSame(2, $status->unseen);
        $this->assertGreaterThan(0, $status->uidValidity);

        $all = $reader->summariesAfter('INBOX', 0, 50);
        $this->assertSame(['Primero', 'Segundo', 'Tercero'], array_map(fn ($s) => $s->subject, $all));
        $this->assertSame('luis@example.com', $all[0]->from->email);
        $this->assertSame('Luis Pérez', $all[0]->from->name);
        $this->assertFalse($all[0]->isSeen());
        $this->assertTrue($all[1]->isSeen());
        $this->assertTrue($all[1]->isFlagged());
        $this->assertSame('abc@example.com', $all[2]->inReplyTo);
        $this->assertSame(['root@example.com', 'abc@example.com'], $all[2]->references);
        $this->assertStringNotContainsString('<', (string) $all[2]->messageId);

        // Incremental: only what comes after the last seen UID.
        $after = $reader->summariesAfter('INBOX', $all[1]->uid, 50);
        $this->assertSame(['Tercero'], array_map(fn ($s) => $s->subject, $after));
        $this->assertSame([], $reader->summariesAfter('INBOX', $all[2]->uid, 50));
    }

    public function test_reads_full_message_with_html_and_attachment(): void
    {
        $boundary = 'b1';
        $raw = $this->raw('Con adjunto', implode("\r\n", [
            "--{$boundary}",
            'Content-Type: multipart/alternative; boundary="b2"',
            '',
            '--b2',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'Texto plano',
            '--b2',
            'Content-Type: text/html; charset=utf-8',
            '',
            '<p>Hola <b>HTML</b></p>',
            '--b2--',
            "--{$boundary}",
            'Content-Type: text/plain; name="notas.txt"',
            'Content-Disposition: attachment; filename="notas.txt"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('contenido'),
            "--{$boundary}--",
        ]), ['Content-Type' => "multipart/mixed; boundary=\"{$boundary}\""]);
        $this->append($raw);

        $reader = $this->reader();
        $uid = $reader->summariesAfter('INBOX', 0, 1)[0]->uid;
        $message = $reader->message('INBOX', $uid);

        $this->assertNotNull($message);
        $this->assertTrue($message->summary->hasAttachments);
        $this->assertStringContainsString('<b>HTML</b>', $message->html);
        $this->assertStringContainsString('Texto plano', $message->text);
        $this->assertCount(1, $message->attachments);
        $this->assertSame('notas.txt', $message->attachments[0]->filename);
        $this->assertSame(9, $message->attachments[0]->size);
        $this->assertSame('contenido', $reader->attachment('INBOX', $uid, 0));
        $this->assertNull($reader->attachment('INBOX', $uid, 5));
        $this->assertNull($reader->message('INBOX', 999999));
    }

    public function test_flags_can_be_added_removed_and_resynced(): void
    {
        $this->append($this->raw('Uno'));
        $this->append($this->raw('Dos'));
        $store = $this->reader();
        [$a, $b] = array_map(fn ($s) => $s->uid, $store->summariesAfter('INBOX', 0, 10));

        $store->addFlags('INBOX', [$a, $b], ['\\Seen']);
        $store->addFlags('INBOX', [$b], ['\\Flagged']);
        $store->removeFlags('INBOX', [$a], ['\\Seen']);

        $flags = $this->reader()->flags('INBOX', $a, $b);
        $this->assertNotContains('\\Seen', $flags[$a]);
        $this->assertContains('\\Seen', $flags[$b]);
        $this->assertContains('\\Flagged', $flags[$b]);
    }

    public function test_folder_lifecycle_and_message_operations(): void
    {
        $this->append($this->raw('Mover'));
        $this->append($this->raw('Borrar'));
        $store = $this->reader();
        [$move, $delete] = array_map(fn ($s) => $s->uid, $store->summariesAfter('INBOX', 0, 10));

        $store->createFolder('Proyectos');
        $store->copy('INBOX', [$move], 'Proyectos');
        $this->assertSame(1, $store->folderStatus('Proyectos')->messages);

        $store->renameFolder('Proyectos', 'Clientes');
        $paths = array_map(fn ($f) => $f->path, $this->reader()->folders());
        $this->assertContains('Clientes', $paths);
        $this->assertNotContains('Proyectos', $paths);

        $store->createFolder('Archivo');
        $store->move('INBOX', [$move], 'Archivo');
        $store->expunge('INBOX', [$delete]);

        $fresh = $this->reader();
        $this->assertSame(0, $fresh->folderStatus('INBOX')->messages);
        $this->assertSame(1, $fresh->folderStatus('Archivo')->messages);
        $this->assertSame([], $fresh->flags('INBOX', 1, 1000));

        $fresh->deleteFolder('Clientes');
        $this->assertNotContains('Clientes', array_map(fn ($f) => $f->path, $this->reader()->folders()));
    }

    public function test_append_returns_uid_and_keeps_flags(): void
    {
        $store = $this->reader();
        $store->createFolder('Sent');
        $uid = $store->append('Sent', $this->raw('Enviado'), ['\\Seen']);

        $this->assertNotNull($uid);
        $summary = $this->reader()->summariesAfter('Sent', 0, 10)[0];
        $this->assertSame($uid, $summary->uid);
        $this->assertTrue($summary->isSeen());
    }
}
