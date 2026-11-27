<?php

namespace Tests\Integration\Webmail;

use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\MailMessage;
use App\Models\User;
use App\Webmail\Data\FolderRole;
use App\Webmail\Security\HostGuard;
use App\Webmail\Stores\ImapStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Real Dovecot + Mailpit from docker-compose, through the HTTP API with the
 * real MailConnector. Skipped when the dev servers are down.
 */
class ComposeFlowTest extends TestCase
{
    use DevServers;
    use RefreshDatabase;

    private User $user;

    private MailAccount $account;

    private string $login;

    private ImapStore $remote;

    protected function setUp(): void
    {
        parent::setUp();

        $imap = $this->imapConfig();
        $smtp = $this->smtpConfig();
        $this->requireServer($imap['host'], $imap['port']);
        $this->requireServer($smtp['host'], $smtp['port']);

        config(['webmail.allow_private_hosts' => true, 'webmail.dev_ports' => [1993, 1025]]);
        $this->app->forgetInstance(HostGuard::class);

        $this->login = $this->freshUser();
        $this->user = User::create(['name' => 'Ana', 'email' => 'ana@example.com', 'password' => 'secret-password', 'is_active' => true]);
        $this->account = MailAccount::factory()->create([
            'user_id' => $this->user->id, 'name' => 'Ana', 'email' => $this->login,
            'incoming_config' => $this->imapConfig($this->login),
            'outgoing_config' => $smtp,
        ]);
        $this->remote = new ImapStore($this->imapConfig($this->login));
    }

    /** @return array<int, \App\Webmail\Data\MessageSummary> */
    private function summaries(string $folder): array
    {
        return $this->remote->summariesAfter($folder, 0, 50);
    }

    private function cacheFolder(string $path, ?FolderRole $role): MailFolder
    {
        return $this->account->folders()->create(['path' => $path, 'name' => $path, 'role' => $role]);
    }

    public function test_send_reaches_mailpit_and_is_appended_to_a_created_sent_folder(): void
    {
        $subject = 'Compose '.bin2hex(random_bytes(4));

        $res = $this->actingAs($this->user)->postJson('/mail/api/send', [
            'account_id' => $this->account->id, 'mode' => 'new', 'to' => ['luis@example.com'],
            'subject' => $subject, 'html' => '<p>Hola <b>mundo</b></p>',
        ])->assertOk();

        $this->assertNull($res->json('warning'));

        $search = Http::get('http://127.0.0.1:8025/api/v1/search', ['query' => "subject:\"{$subject}\""])->json();
        $this->assertSame(1, $search['messages_count'] ?? null, 'Message not found in Mailpit');

        $copies = $this->summaries('Sent');
        $this->assertCount(1, $copies);
        $this->assertSame($subject, $copies[0]->subject);
        $this->assertSame($res->json('message_id'), $copies[0]->messageId);
        $this->assertTrue($copies[0]->isSeen());
    }

    public function test_flags_move_label_and_delete_against_dovecot(): void
    {
        $raw = "From: carla@remote.test\r\nTo: {$this->login}\r\nSubject: Real\r\nMessage-ID: <real-1@remote.test>\r\nDate: ".date('r')."\r\n\r\nHola\r\n";
        $uid = $this->remote->append('INBOX', $raw);
        $this->assertNotNull($uid);

        $inbox = $this->cacheFolder('INBOX', FolderRole::Inbox);
        $row = new MailMessage;
        $row->forceFill([
            'mail_account_id' => $this->account->id, 'mail_folder_id' => $inbox->id, 'uid' => $uid,
            'message_id' => 'real-1@remote.test', 'thread_key' => 'real-1@remote.test', 'subject' => 'Real',
        ])->save();

        $act = fn (string $action, array $extra = []) => $this->actingAs($this->user)
            ->postJson('/mail/api/messages/actions', ['ids' => [$row->id], 'action' => $action, ...$extra]);

        $act('read')->assertOk();
        $this->assertContains('\\Seen', $this->remote->flags('INBOX', $uid, $uid)[$uid]);
        $act('star')->assertOk();
        $this->assertContains('\\Flagged', $this->remote->flags('INBOX', $uid, $uid)[$uid]);
        $act('unstar')->assertOk();
        $act('unread')->assertOk();
        $flags = $this->remote->flags('INBOX', $uid, $uid)[$uid];
        $this->assertNotContains('\\Seen', $flags);
        $this->assertNotContains('\\Flagged', $flags);

        // Label = copy into a label folder created through the API.
        $label = $this->actingAs($this->user)->postJson('/mail/api/labels', ['account_id' => $this->account->id, 'name' => 'Clientes'])
            ->assertCreated()->json('id');
        $act('label', ['target_folder_id' => $label])->assertOk();
        $this->assertCount(1, $this->summaries('Clientes'));

        // Archive = move to an Archive folder created on demand; the cached row goes away.
        $act('archive')->assertOk();
        $this->assertSame([], $this->summaries('INBOX'));
        $this->assertCount(1, $this->summaries('Archive'));
        $this->assertNull(MailMessage::find($row->id));
        $this->assertSame(FolderRole::Archive, $this->account->folders()->where('path', 'Archive')->first()->role);

        // The sync would cache the label copy; then unlabel removes it remotely by Message-ID.
        $clientes = MailFolder::find($label);
        $copy = $this->summaries('Clientes')[0];
        $copyRow = new MailMessage;
        $copyRow->forceFill([
            'mail_account_id' => $this->account->id, 'mail_folder_id' => $clientes->id, 'uid' => $copy->uid,
            'message_id' => 'real-1@remote.test', 'thread_key' => 'real-1@remote.test',
        ])->save();
        $this->actingAs($this->user)->postJson('/mail/api/messages/actions', ['ids' => [$copyRow->id], 'action' => 'unlabel', 'target_folder_id' => $label])
            ->assertOk();
        $this->assertSame([], $this->summaries('Clientes'));

        // Delete forever is refused outside trash/junk.
        $archived = $this->summaries('Archive')[0];
        $archiveRow = new MailMessage;
        $archiveRow->forceFill([
            'mail_account_id' => $this->account->id,
            'mail_folder_id' => $this->account->folders()->where('path', 'Archive')->value('id'),
            'uid' => $archived->uid, 'thread_key' => 'x',
        ])->save();
        $this->actingAs($this->user)->postJson('/mail/api/messages/actions', ['ids' => [$archiveRow->id], 'action' => 'delete_forever'])
            ->assertStatus(422);
        $this->assertCount(1, $this->summaries('Archive'));
    }

    public function test_draft_roundtrip_against_dovecot(): void
    {
        $payload = ['account_id' => $this->account->id, 'to' => ['luis@example.com'], 'subject' => 'Borrador real', 'html' => '<p>v1</p>'];

        $first = $this->actingAs($this->user)->postJson('/mail/api/drafts', $payload)->assertOk();
        $this->assertNotNull($first->json('id'), 'Dovecot supports UIDPLUS, so the draft id is cached');
        $this->assertCount(1, $this->summaries('Drafts'));

        $second = $this->actingAs($this->user)->postJson('/mail/api/drafts', [...$payload, 'draft_id' => $first->json('id'), 'subject' => 'Borrador v2'])->assertOk();
        $drafts = $this->summaries('Drafts');
        $this->assertCount(1, $drafts);
        $this->assertSame('Borrador v2', $drafts[0]->subject);
        $this->assertContains('\\Draft', $drafts[0]->flags);

        $this->actingAs($this->user)->deleteJson('/mail/api/drafts/'.$second->json('id'))->assertOk();
        $this->assertSame([], $this->summaries('Drafts'));
    }
}
