<?php

namespace Tests\Feature\Webmail;

use App\Models\Mailbox;
use App\Models\MailMessage;
use App\Webmail\Data\Address;
use App\Webmail\Data\AttachmentInfo;
use App\Webmail\Data\FolderRole;
use App\Webmail\Data\MessageContent;
use App\Webmail\Data\MessageSummary;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\Mime\Email;

class SendApiTest extends WebmailApiTestCase
{
    private function send(array $data, array $files = [])
    {
        return $this->actingAs($this->user)->post('/mail/api/send', [
            'account_id' => $this->account->id,
            'mode' => 'new',
            'to' => ['luis@example.com'],
            'cc' => [],
            'bcc' => [],
            'subject' => 'Hola',
            'html' => '<p>Texto <b>negrita</b></p>',
            ...$data,
            ...($files ? ['attachments' => $files] : []),
        ], ['Accept' => 'application/json']);
    }

    private function sent(): Email
    {
        $this->assertCount(1, $this->sender->sent, 'expected exactly one sent message');

        return $this->sender->sent[0];
    }

    /** Cached original in INBOX plus its live content on the fake server. */
    private function original(array $attrs = [], array $attachments = []): MailMessage
    {
        $inbox = $this->folder(FolderRole::Inbox);
        $m = $this->message($inbox, [
            'uid' => 42, 'message_id' => 'orig@remote.test', 'subject' => 'Presupuesto',
            'references' => ['root@remote.test'], 'from_email' => 'carla@remote.test', 'from_name' => 'Carla',
            ...$attrs,
        ]);
        $this->store->contents['INBOX:42'] = new MessageContent(
            summary: new MessageSummary(42, 'orig@remote.test', null, ['root@remote.test'], 'Presupuesto',
                new Address('carla@remote.test', 'Carla'), [new Address('ana@acme.test')], [],
                CarbonImmutable::parse('2026-03-01 10:00'), [], 100, $attachments !== []),
            html: '<p>Mira el <script>alert(1)</script>presupuesto</p>',
            text: 'Mira el presupuesto',
            attachments: $attachments,
            replyTo: null,
        );

        return $m;
    }

    public function test_new_message_headers_body_and_sent_copy(): void
    {
        $sentFolder = $this->folder(FolderRole::Sent);

        $res = $this->send(['bcc' => ['oculto@example.com']])->assertOk()->assertJson(['warning' => null]);

        $email = $this->sent();
        $this->assertSame('ana@acme.test', $email->getFrom()[0]->getAddress());
        $this->assertSame('Ana Pérez', $email->getFrom()[0]->getName());
        $this->assertSame('Hola', $email->getSubject());
        $this->assertSame('<p>Texto <b>negrita</b></p>', $email->getHtmlBody());
        $this->assertSame('Texto negrita', $email->getTextBody());

        $id = trim($email->getHeaders()->get('Message-ID')->getBodyAsString(), '<>');
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}@acme\.test$/', $id);
        $this->assertSame($id, $res->json('message_id'));

        // Sent copy: exact same bytes, \Seen, Bcc is not leaked into the headers.
        [$append] = $this->store->callsTo('append');
        $this->assertSame($sentFolder->path, $append[0]);
        $this->assertSame($email->toString(), $append[1]);
        $this->assertSame(['\\Seen'], $append[2]);
        $this->assertStringContainsString("Message-ID: <{$id}>", $append[1]);
        $this->assertStringNotContainsString('oculto@example.com', $append[1]);
        $this->assertCount(1, $email->getBcc());
    }

    public function test_sent_copy_shows_in_sent_immediately_and_sync_does_not_duplicate_it(): void
    {
        $sentFolder = $this->folder(FolderRole::Sent);
        $this->store->appendUid = 77;

        $id = $this->send(['bcc' => ['oculto@example.com']])->assertOk()->json('message_id');

        $sent = $this->actingAs($this->user)->getJson('/mail/api/conversations?view=sent')->assertOk()->json('data');
        $this->assertCount(1, $sent);
        $this->assertSame('Hola', $sent[0]['subject']);
        $this->assertTrue($sent[0]['is_seen']);

        $row = MailMessage::where('mail_folder_id', $sentFolder->id)->sole();
        $this->assertSame([77, $id, false], [(int) $row->uid, $row->message_id, $row->is_draft]);
        $this->assertSame(1, $sentFolder->fresh()->total_count);
    }

    public function test_sent_folder_is_created_when_missing(): void
    {
        $this->send([])->assertOk();

        $this->assertSame([['Sent']], $this->store->callsTo('createFolder'));
        $this->assertSame('Sent', $this->store->callsTo('append')[0][0]);
        $this->assertSame(FolderRole::Sent, $this->account->folders()->where('path', 'Sent')->first()->role);
    }

    public function test_reply_headers_subject_quote_and_answered(): void
    {
        $this->folder(FolderRole::Sent);
        $m = $this->original();

        $this->send(['mode' => 'reply', 'source_message_id' => $m->id, 'subject' => 'Presupuesto', 'to' => ['carla@remote.test']])->assertOk();

        $email = $this->sent();
        $this->assertSame('Re: Presupuesto', $email->getSubject());
        $raw = $email->toString();
        $this->assertStringContainsString('In-Reply-To: <orig@remote.test>', $raw);
        $this->assertMatchesRegularExpression('/References: <root@remote\.test> <orig@remote\.test>\r\n/', $raw);
        $this->assertStringContainsString('escribió:', $email->getHtmlBody());
        $this->assertStringContainsString('<blockquote', $email->getHtmlBody());
        $this->assertStringContainsString('presupuesto', $email->getHtmlBody());
        $this->assertStringNotContainsString('<script', $email->getHtmlBody());
        $this->assertStringContainsString('> Mira el presupuesto', $email->getTextBody());

        $this->assertSame([['INBOX', [42], ['\\Answered']]], $this->store->callsTo('addFlags'));
        $this->assertTrue($m->fresh()->is_answered);
    }

    public function test_re_prefix_is_not_duplicated(): void
    {
        $m = $this->original();
        $this->send(['mode' => 'reply', 'source_message_id' => $m->id, 'subject' => 'RE: Presupuesto'])->assertOk();

        $this->assertSame('RE: Presupuesto', $this->sent()->getSubject());
    }

    public function test_reply_all_excludes_own_address(): void
    {
        $m = $this->original();
        $this->send([
            'mode' => 'reply_all', 'source_message_id' => $m->id,
            'to' => ['carla@remote.test', 'ANA@acme.test'], 'cc' => ['ana@acme.test', 'otro@remote.test'],
        ])->assertOk();

        $email = $this->sent();
        $this->assertSame(['carla@remote.test'], array_map(fn ($a) => $a->getAddress(), $email->getTo()));
        $this->assertSame(['otro@remote.test'], array_map(fn ($a) => $a->getAddress(), $email->getCc()));
    }

    public function test_forward_reforwards_original_attachments_without_in_reply_to(): void
    {
        $info = new AttachmentInfo(0, 'oferta.pdf', 'application/pdf', 5, null, false);
        $m = $this->original(attachments: [$info]);
        $this->store->attachments['INBOX:42:0'] = 'PDF-1';

        $this->send(['mode' => 'forward', 'source_message_id' => $m->id, 'subject' => 'Presupuesto', 'to' => ['jefe@example.com']])->assertOk();

        $email = $this->sent();
        $this->assertSame('Fwd: Presupuesto', $email->getSubject());
        $this->assertCount(1, $email->getAttachments());
        $this->assertSame('oferta.pdf', $email->getAttachments()[0]->getFilename());
        $this->assertSame('PDF-1', $email->getAttachments()[0]->getBody());
        $this->assertStringNotContainsString('In-Reply-To', $email->toString());
        $this->assertStringContainsString('Mensaje reenviado', $email->getTextBody());
        $this->assertSame([], $this->store->callsTo('addFlags'), 'forward does not mark \\Answered');
    }

    public function test_uploaded_attachments_are_attached(): void
    {
        $this->send([], [UploadedFile::fake()->createWithContent('nota.txt', 'hola mundo')])->assertOk();

        $att = $this->sent()->getAttachments();
        $this->assertCount(1, $att);
        $this->assertSame('nota.txt', $att[0]->getFilename());
        $this->assertSame('hola mundo', $att[0]->getBody());
    }

    public function test_attachment_total_size_limit(): void
    {
        config(['webmail.compose.max_attachments_mb' => 1]);

        $this->send([], [
            UploadedFile::fake()->create('a.bin', 700),
            UploadedFile::fake()->create('b.bin', 700),
        ])->assertStatus(422)->assertJsonValidationErrors('attachments');
        $this->assertSame([], $this->sender->sent);
    }

    public function test_send_failure_stores_nothing_and_returns_502(): void
    {
        $m = $this->original();
        $this->sender->fail = true;

        $this->send(['mode' => 'reply', 'source_message_id' => $m->id])->assertStatus(502)->assertJsonPath('message', 'El envío falló: simulado');

        $this->assertSame([], $this->store->callsTo('append'));
        $this->assertSame([], $this->store->callsTo('addFlags'));
        $this->assertFalse($m->fresh()->is_answered);
    }

    public function test_append_failure_still_returns_200_with_warning(): void
    {
        $this->folder(FolderRole::Sent);
        $this->store->failOn = ['append'];

        $this->send([])->assertOk()->assertJsonPath('warning', fn ($w) => str_contains($w, 'Enviados'));
        $this->assertCount(1, $this->sender->sent);
    }

    public function test_draft_is_deleted_after_sending(): void
    {
        $this->folder(FolderRole::Sent);
        $drafts = $this->folder(FolderRole::Drafts, attrs: ['total_count' => 1]);
        $draft = $this->message($drafts, ['uid' => 9, 'is_draft' => true]);

        $this->send(['draft_id' => $draft->id])->assertOk();

        $this->assertSame([['Drafts', [9]]], $this->store->callsTo('expunge'));
        $this->assertNull(MailMessage::find($draft->id));
    }

    public function test_header_injection_is_rejected(): void
    {
        $this->send(['subject' => "Hola\r\nBcc: victima@example.com"])->assertStatus(422)->assertJsonValidationErrors('subject');
        $this->send(['to' => ["a@example.com\r\nBcc: v@example.com"]])->assertStatus(422);
        $this->send(['to' => ["a@example.com\nBcc: v@example.com"]])->assertStatus(422);
        $this->assertSame([], $this->sender->sent);
    }

    public function test_recipients_are_validated(): void
    {
        $this->send(['to' => []])->assertStatus(422);
        $this->send(['to' => ['no-es-un-email']])->assertStatus(422);
        config(['webmail.compose.max_recipients' => 2]);
        $this->send(['to' => ['a@x.com', 'b@x.com', 'c@x.com']])->assertStatus(422);
        $this->assertSame([], $this->sender->sent);
    }

    public function test_display_name_addresses_are_accepted(): void
    {
        $this->send(['to' => ['Luis Gómez <luis@example.com>']])->assertOk();
        $this->assertSame('Luis Gómez', $this->sent()->getTo()[0]->getName());
    }

    public function test_cannot_send_from_or_reply_to_foreign_data(): void
    {
        $foreign = $this->otherUserMessage();

        $this->send(['account_id' => $foreign->mail_account_id])->assertNotFound();
        $this->send(['mode' => 'reply', 'source_message_id' => $foreign->id])->assertNotFound();
        $this->assertSame([], $this->sender->sent);
    }

    public function test_local_mailbox_daily_limit_applies_only_to_matching_accounts(): void
    {
        $this->folder(FolderRole::Sent);
        $mailbox = $this->localMailbox(limit: 1);

        $this->send([])->assertOk();
        $this->assertSame(1, $mailbox->fresh()->daily_send_count);

        $this->send([])->assertStatus(429);
        $this->assertCount(1, $this->sender->sent);
    }

    public function test_mailbox_without_send_permission_says_so_instead_of_daily_limit(): void
    {
        $this->folder(FolderRole::Sent);
        $this->localMailbox(limit: 100)->update(['can_send' => false]);

        $this->send([])->assertStatus(403)->assertJsonPath('message', fn ($m) => str_contains($m, 'Puede Enviar'));
        $this->assertCount(0, $this->sender->sent);
    }

    public function test_external_account_has_no_daily_limit(): void
    {
        $this->folder(FolderRole::Sent);
        // A mailbox with another address exists and is exhausted: irrelevant.
        $this->localMailbox(limit: 0, email: 'otro@acme.test');

        $this->send([])->assertOk();
    }

    public function test_per_user_rate_limit(): void
    {
        config(['webmail.compose.send_per_minute' => 2]);
        RateLimiter::clear('webmail-send:'.$this->user->id);

        $this->send([])->assertOk();
        $this->send([])->assertOk();
        $this->send([])->assertStatus(429);
        $this->assertCount(2, $this->sender->sent);
    }

    private function localMailbox(int $limit, string $email = 'ana@acme.test'): Mailbox
    {
        $domain = \App\Models\Domain::create(['name' => 'acme.test', 'is_active' => true]);

        return Mailbox::create([
            'domain_id' => $domain->id, 'local_part' => strtok($email, '@'), 'email' => $email,
            'password' => 'secret-password', 'quota_mb' => 100, 'is_active' => true, 'can_send' => true,
            'daily_send_limit' => $limit, 'daily_send_count' => 0,
        ]);
    }
}
