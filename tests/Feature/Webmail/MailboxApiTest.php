<?php

namespace Tests\Feature\Webmail;

use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\MailMessage;
use App\Models\User;
use App\Webmail\Data\AttachmentInfo;
use App\Webmail\Data\FolderRole;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\Sync\AccountSynchronizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\WebmailTestCase;

class MailboxApiTest extends WebmailTestCase
{
    private User $user;

    private MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->makeUser();
        $this->account = $this->makeAccount($this->user);
        $this->remote->addFolder('Sent', FolderRole::Sent);
        $this->remote->addFolder('Trash', FolderRole::Trash);
        $this->remote->addFolder('Junk', FolderRole::Junk);
        $this->remote->addFolder('Drafts', FolderRole::Drafts);
        $this->remote->addFolder('Clientes');
        config(['webmail.sync.snippets_per_pass' => 100]);
    }

    private function sync(?MailAccount $account = null): void
    {
        app(AccountSynchronizer::class)->sync($account ?? $this->account);
    }

    private function api(string $path, array $query = [])
    {
        return $this->actingAs($this->user)->getJson('/mail/api/'.$path.($query ? '?'.http_build_query($query) : ''));
    }

    private function folderId(string $path): int
    {
        return MailFolder::where('mail_account_id', $this->account->id)->where('path', $path)->value('id');
    }

    // ---- Auth ------------------------------------------------------------

    public function test_guests_are_redirected(): void
    {
        $this->get('/mail/api/folders')->assertRedirect('/mail/login');
    }

    public function test_folders_lists_only_own_accounts_and_hides_credentials(): void
    {
        $this->remote->deliver('INBOX', 'Uno');
        $this->sync();
        $other = $this->makeAccount($this->makeUser('bea@example.com'), 'bea@local.test');
        $this->sync($other);

        $response = $this->api('folders')->assertOk();

        $response->assertJsonCount(6) // INBOX, Sent, Trash, Junk, Drafts, Clientes
            ->assertJsonFragment(['path' => 'INBOX', 'role' => 'inbox', 'total_count' => 1, 'unseen_count' => 1, 'account_id' => $this->account->id])
            ->assertJsonMissingPath('0.incoming_config');
        $this->assertSame([$this->account->id], collect($response->json())->pluck('account_id')->unique()->values()->all());
        $this->assertStringNotContainsString('password', $response->getContent());
    }

    // ---- Conversations ---------------------------------------------------

    public function test_conversations_group_threads_across_folders_and_show_the_latest_message(): void
    {
        $this->remote->deliver('INBOX', 'Plan', messageId: 'root@x', from: 'luis@example.com', text: 'Primero');
        $this->remote->deliver('Sent', 'Re: Plan', messageId: 'r1@x', inReplyTo: 'root@x', references: ['root@x'], from: 'ana@local.test', flags: ['\\Seen']);
        $latest = $this->remote->deliver('INBOX', 'Re: Re: Plan', messageId: 'r2@x', inReplyTo: 'r1@x', references: ['root@x', 'r1@x'], from: 'luis@example.com', text: 'Ultimo mensaje');
        $this->remote->deliver('INBOX', 'Aparte', messageId: 'o@x', flags: ['\\Seen', '\\Flagged']);
        $this->sync();

        $data = $this->api('conversations', ['view' => 'inbox'])->assertOk()->json('data');

        $this->assertCount(2, $data);
        $thread = collect($data)->firstWhere('thread_key', 'root@x');
        $this->assertSame(MailMessage::where('message_id', 'r2@x')->value('id'), $thread['id']);
        $this->assertSame('Re: Re: Plan', $thread['subject']);
        $this->assertSame('Ultimo mensaje', $thread['snippet']);
        $this->assertSame(3, $thread['message_count'], 'counts the Sent reply too');
        $inboxIds = MailMessage::whereIn('message_id', ['root@x', 'r2@x'])->orderBy('id')->pluck('id')->all();
        $this->assertSame($inboxIds, $thread['message_ids'], 'actions target only the Inbox copies, not the Sent reply');
        $this->assertSame(['luis@example.com', 'ana@local.test'], array_column($thread['participants'], 'email'));
        $this->assertFalse($thread['is_seen']);
        $this->assertFalse($thread['has_attachments']);
        $this->assertNull($data[1]['labels'][0] ?? null);

        $aside = collect($data)->firstWhere('thread_key', 'o@x');
        $this->assertTrue($aside['is_seen']);
        $this->assertTrue($aside['is_flagged']);
    }

    public function test_views(): void
    {
        $this->remote->deliver('INBOX', 'Inbox leido', flags: ['\\Seen']);
        $this->remote->deliver('INBOX', 'Inbox sin leer');
        $this->remote->deliver('INBOX', 'Inbox estrella', flags: ['\\Seen', '\\Flagged']);
        $this->remote->deliver('Sent', 'Enviado', flags: ['\\Seen']);
        $this->remote->deliver('Drafts', 'Borrador', flags: ['\\Draft']);
        $this->remote->deliver('Junk', 'Spam', flags: ['\\Flagged']);
        $this->remote->deliver('Trash', 'Papelera');
        $this->remote->deliver('Clientes', 'Etiquetado');
        $this->sync();

        $subjects = fn (string $view) => collect($this->api('conversations', ['view' => $view])->assertOk()->json('data'))->pluck('subject')->sort()->values()->all();

        $this->assertSame(['Inbox estrella', 'Inbox leido', 'Inbox sin leer'], $subjects('inbox'));
        $this->assertSame(['Inbox estrella'], $subjects('starred'), 'starred excludes spam/trash');
        $this->assertSame(['Enviado'], array_values(array_diff($subjects('sent'), [])));
        $this->assertSame(['Borrador'], $subjects('drafts'));
        $this->assertSame(['Spam'], $subjects('spam'));
        $this->assertSame(['Papelera'], $subjects('trash'));
        $this->assertSame(['Borrador', 'Enviado', 'Etiquetado', 'Inbox estrella', 'Inbox leido', 'Inbox sin leer'], $subjects('all'));
        $this->assertSame(['Borrador', 'Etiquetado', 'Inbox sin leer'], $subjects('unread'));
    }

    public function test_filter_by_folder_and_labels(): void
    {
        $this->remote->deliver('INBOX', 'Hilo', messageId: 'root@x');
        $this->remote->deliver('Clientes', 'Re: Hilo', messageId: 'c@x', inReplyTo: 'root@x', references: ['root@x']);
        $this->remote->deliver('Clientes', 'Solo etiqueta');
        $this->sync();

        $label = $this->api('conversations', ['folder_id' => $this->folderId('Clientes')])->assertOk()->json('data');
        $this->assertCount(2, $label);
        $this->assertSame([['folder_id' => $this->folderId('Clientes'), 'name' => 'Clientes']], collect($label)->firstWhere('thread_key', 'root@x')['labels']);

        $inbox = $this->api('conversations')->json('data');
        $this->assertSame([['folder_id' => $this->folderId('Clientes'), 'name' => 'Clientes']], $inbox[0]['labels'], 'inbox thread shows its label');
    }

    public function test_filter_by_account(): void
    {
        $second = $this->makeAccount($this->user, 'b@local.test');
        $this->remote->deliver('INBOX', 'Uno');
        $this->sync();
        $this->sync($second);

        $this->assertCount(2, $this->api('conversations')->json('data'));
        $this->assertCount(1, $this->api('conversations', ['account_id' => $second->id])->json('data'));
        $this->api('conversations', ['account_id' => 999999])->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_search_matches_subject_sender_and_snippet(): void
    {
        $this->remote->deliver('INBOX', 'Factura noviembre', from: 'conta@acme.test', text: 'Adjunto el pago');
        $this->remote->deliver('INBOX', 'Otra cosa', from: 'luis@example.com', text: 'Reunión de viernes');
        $this->remote->deliver('INBOX', '100% descuento', text: 'x');
        $this->sync();

        $search = fn (string $q) => collect($this->api('conversations', ['q' => $q])->json('data'))->pluck('subject')->all();

        $this->assertSame(['Factura noviembre'], $search('factura'));
        $this->assertSame(['Factura noviembre'], $search('acme'));
        $this->assertSame(['Otra cosa'], $search('viernes'));
        $this->assertSame(['100% descuento'], $search('100%'));
        $this->assertSame(['100% descuento'], $search('%'), 'a literal % is not a wildcard');
        $this->assertSame([], $search('1_0'), '_ is not a wildcard');
    }

    public function test_cursor_pagination_is_stable_with_equal_dates(): void
    {
        $same = CarbonImmutable::parse('2026-11-27 12:00:00');
        for ($i = 1; $i <= 120; $i++) {
            $this->remote->deliver('INBOX', "M{$i}", date: $i <= 60 ? $same : $same->addMinutes($i));
        }
        $this->remote->deliver('INBOX', 'X', date: $same);
        config(['webmail.sync.initial_messages' => 1000, 'webmail.sync.snippets_per_pass' => 0]);
        $this->sync();

        $seen = [];
        $cursor = null;
        $pages = 0;

        do {
            $page = $this->api('conversations', array_filter(['cursor' => $cursor]))->assertOk()->json();
            $seen = array_merge($seen, array_column($page['data'], 'id'));
            $cursor = $page['next_cursor'];
            $pages++;
        } while ($cursor !== null && $pages < 10);

        $this->assertSame(3, $pages);
        $this->assertCount(121, $seen);
        $this->assertSame($seen, array_values(array_unique($seen)), 'no duplicates across pages');
        $this->assertSame(
            MailMessage::orderByDesc('date')->orderByDesc('id')->pluck('id')->all(),
            $seen,
        );
    }

    public function test_conversation_list_uses_a_constant_number_of_queries(): void
    {
        config(['webmail.sync.initial_messages' => 1000, 'webmail.sync.snippets_per_pass' => 0]);

        for ($i = 1; $i <= 300; $i++) {
            // 100 threads of 3 messages, spread across folders.
            $thread = intdiv($i - 1, 3);
            $this->remote->deliver(
                $i % 3 === 0 ? 'Sent' : 'INBOX',
                "Tema {$thread}",
                messageId: "t{$thread}-{$i}@x",
                inReplyTo: $i % 3 === 1 ? null : 't'.$thread.'-'.($i - ($i % 3 === 2 ? 1 : 2)).'@x',
                references: $i % 3 === 1 ? [] : ['t'.$thread.'-'.($i - ($i % 3 === 2 ? 1 : 2)).'@x'],
            );
        }
        $this->sync();
        $this->assertSame(300, MailMessage::count());

        $this->actingAs($this->user);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->getJson('/mail/api/conversations?view=all')->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(50, $response->json('data'));
        // session user + folders + page + thread members (+ auth bookkeeping); never per-row.
        $this->assertLessThanOrEqual(8, $queries, "conversation list ran {$queries} queries");

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/mail/api/conversations?view=all&q=Tema')->assertOk();
        $this->assertLessThanOrEqual(8, count(DB::getQueryLog()));
    }

    // ---- Thread ----------------------------------------------------------

    public function test_thread_returns_live_bodies_and_sanitised_html(): void
    {
        $this->remote->deliver('INBOX', 'Plan', messageId: 'root@x', html: '<p onclick="x()">Hola</p><script>alert(1)</script><img src="https://track.test/p.gif">', text: 'Hola');
        $this->remote->deliver('Sent', 'Re: Plan', messageId: 'r@x', inReplyTo: 'root@x', references: ['root@x'], text: 'Respuesta', html: null, flags: ['\\Seen']);
        $this->sync();
        $id = MailMessage::where('message_id', 'r@x')->value('id');

        $json = $this->api("messages/{$id}/thread")->assertOk()->json();

        $this->assertCount(2, $json);
        $this->assertSame('Plan', $json[0]['subject']);
        $this->assertStringStartsWith('<p>Hola</p>', trim($json[0]['html']));
        $this->assertStringNotContainsString('track.test', $json[0]['html']);
        $this->assertStringNotContainsString('script', $json[0]['html']);
        $this->assertTrue($json[0]['remote_images_blocked']);
        $this->assertSame('Hola', $json[0]['text']);
        $this->assertNull($json[1]['html']);
        $this->assertFalse($json[1]['remote_images_blocked']);
        $this->assertSame('Respuesta', $json[1]['text']);
        $this->assertSame(['email' => 'luis@example.com', 'name' => 'Luis'], $json[0]['from']);
        $this->assertSame([['email' => 'ana@local.test', 'name' => 'Ana']], $json[0]['to']);
    }

    public function test_remote_images_can_be_allowed_with_a_parameter(): void
    {
        $uid = $this->remote->deliver('INBOX', 'Pixel', html: '<img src="https://cdn.test/p.png">');
        $this->sync();
        $id = MailMessage::where('uid', $uid)->value('id');

        $blocked = $this->api("messages/{$id}/thread")->json('0');
        $this->assertTrue($blocked['remote_images_blocked']);
        $this->assertStringNotContainsString('cdn.test', $blocked['html']);

        $allowed = $this->api("messages/{$id}/thread", ['images' => 1])->json('0');
        $this->assertFalse($allowed['remote_images_blocked']);
        $this->assertStringContainsString('https://cdn.test/p.png', $allowed['html']);
    }

    public function test_inline_cid_images_resolve_to_attachment_urls(): void
    {
        $uid = $this->remote->deliver(
            'INBOX', 'Logo',
            html: '<p>Hi</p><img src="cid:logo@x">',
            attachments: [new AttachmentInfo(0, 'logo.png', 'image/png', 4, '<logo@x>', true)],
            blobs: ['PNG!'],
        );
        $this->sync();
        $id = MailMessage::where('uid', $uid)->value('id');

        $json = $this->api("messages/{$id}/thread")->json('0');

        $this->assertStringContainsString("src=\"/mail/api/messages/{$id}/attachments/0\"", $json['html']);
        $this->assertFalse($json['remote_images_blocked']);
        $this->assertSame([[
            'index' => 0, 'filename' => 'logo.png', 'content_type' => 'image/png', 'size' => 4, 'inline' => true,
            'url' => "/mail/api/messages/{$id}/attachments/0",
        ]], $json['attachments']);
    }

    public function test_mail_to_yourself_counts_and_shows_once_like_gmail(): void
    {
        // Same message, two physical copies: the Sent copy and the delivered one.
        $this->remote->deliver('Sent', 'A mí mismo', messageId: 'self@x', from: 'ana@local.test', text: 'Nota', flags: ['\\Seen']);
        $this->remote->deliver('INBOX', 'A mí mismo', messageId: 'self@x', from: 'ana@local.test', text: 'Nota');
        $this->sync();
        $inboxCopy = MailMessage::where('message_id', 'self@x')->whereHas('folder', fn ($q) => $q->where('path', 'INBOX'))->value('id');
        $sentCopy = MailMessage::where('message_id', 'self@x')->whereHas('folder', fn ($q) => $q->where('path', 'Sent'))->value('id');

        $row = collect($this->api('conversations', ['view' => 'inbox'])->json('data'))->firstWhere('thread_key', 'self@x');
        $this->assertSame(1, $row['message_count']);
        $this->assertSame([$inboxCopy], $row['message_ids'], 'actions from Inbox touch only the Inbox copy');

        $fromInbox = $this->api("messages/{$inboxCopy}/thread")->assertOk()->json();
        $this->assertCount(1, $fromInbox);
        $this->assertSame($inboxCopy, $fromInbox[0]['id']);

        $fromSent = $this->api("messages/{$sentCopy}/thread")->assertOk()->json();
        $this->assertSame([$sentCopy], array_column($fromSent, 'id'), 'opened from Sent shows the Sent copy');
    }

    public function test_thread_fills_a_missing_snippet_and_drops_messages_expunged_remotely(): void
    {
        config(['webmail.sync.snippets_per_pass' => 0]);
        $a = $this->remote->deliver('INBOX', 'A', messageId: 'a@x', text: 'Texto de A');
        $this->remote->deliver('INBOX', 'B', messageId: 'b@x', inReplyTo: 'a@x', references: ['a@x']);
        $this->sync();
        $this->assertNull(MailMessage::where('uid', $a)->value('snippet'));

        $this->remote->removeRemotely('INBOX', 2);
        $id = MailMessage::where('uid', $a)->value('id');
        $json = $this->api("messages/{$id}/thread")->assertOk()->json();

        $this->assertCount(1, $json);
        $this->assertSame('Texto de A', MailMessage::find($id)->snippet);
        $this->assertSame(1, MailMessage::count());
    }

    public function test_thread_reports_connection_errors_as_502(): void
    {
        $uid = $this->remote->deliver('INBOX', 'Uno');
        $this->sync();
        $id = MailMessage::where('uid', $uid)->value('id');

        $this->remote->failure = ConnectionFailed::because('Servidor caído');

        $this->api("messages/{$id}/thread")->assertStatus(502)->assertJson(['message' => 'Servidor caído']);
    }

    // ---- Attachments -----------------------------------------------------

    public function test_attachment_download_is_forced_and_not_sniffable(): void
    {
        $uid = $this->remote->deliver(
            'INBOX', 'Doc',
            attachments: [new AttachmentInfo(0, 'informe "Q4"é.html', 'text/html', 9, null, false)],
            blobs: ['<b>hola</b>'],
        );
        $this->sync();
        $id = MailMessage::where('uid', $uid)->value('id');

        $response = $this->actingAs($this->user)->get("/mail/api/messages/{$id}/attachments/0")->assertOk();

        $this->assertSame('<b>hola</b>', $response->getContent());
        $this->assertStringStartsWith('attachment;', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString("filename*=utf-8''", $response->headers->get('Content-Disposition'));
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));

        $this->actingAs($this->user)->get("/mail/api/messages/{$id}/attachments/5")->assertNotFound();
    }

    // ---- Sync endpoint ---------------------------------------------------

    public function test_sync_endpoint_syncs_now(): void
    {
        $this->remote->deliver('INBOX', 'Uno');

        $this->actingAs($this->user)->postJson("/mail/api/accounts/{$this->account->id}/sync")
            ->assertOk()
            ->assertJsonPath('last_error', null)
            ->assertJsonStructure(['last_synced_at']);

        $this->assertSame(1, MailMessage::count());
    }

    public function test_sync_endpoint_reports_remote_failures(): void
    {
        $this->remote->failure = ConnectionFailed::because('Contraseña incorrecta');

        $this->actingAs($this->user)->postJson("/mail/api/accounts/{$this->account->id}/sync")
            ->assertStatus(502)
            ->assertJsonPath('message', 'Contraseña incorrecta')
            ->assertJsonPath('last_error', 'Contraseña incorrecta');
    }

    // ---- Authorisation ---------------------------------------------------

    public function test_other_users_cannot_reach_my_data(): void
    {
        $uid = $this->remote->deliver('INBOX', 'Privado', attachments: [new AttachmentInfo(0, 'a.txt', 'text/plain', 1, null, false)], blobs: ['x']);
        $this->sync();
        $id = MailMessage::where('uid', $uid)->value('id');
        $mine = $this->folderId('INBOX');

        $intruder = $this->makeUser('eve@example.com');
        $this->actingAs($intruder);

        $this->getJson("/mail/api/messages/{$id}/thread")->assertNotFound();
        $this->getJson("/mail/api/messages/{$id}/attachments/0")->assertNotFound();
        $this->postJson("/mail/api/accounts/{$this->account->id}/sync")->assertNotFound();
        $this->getJson('/mail/api/folders')->assertOk()->assertJsonCount(0);
        $this->getJson('/mail/api/conversations?view=all')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/mail/api/conversations?folder_id={$mine}")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/mail/api/conversations?account_id={$this->account->id}&q=Privado")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_super_admin_style_gate_bypass_does_not_expose_other_users_mail(): void
    {
        // AppServiceProvider has Gate::before(super_admin => true). The spatie tables are not
        // migrated in this branch, so simulate the effect: every Gate check passes.
        Gate::before(fn () => true);

        $uid = $this->remote->deliver('INBOX', 'Privado');
        $this->sync();
        $id = MailMessage::where('uid', $uid)->value('id');

        $admin = $this->makeUser('admin@example.com');
        $this->actingAs($admin);

        $this->getJson("/mail/api/messages/{$id}/thread")->assertNotFound();
        $this->getJson("/mail/api/messages/{$id}/attachments/0")->assertNotFound();
        $this->postJson("/mail/api/accounts/{$this->account->id}/sync")->assertNotFound();
        $this->getJson('/mail/api/conversations?view=all')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/mail/api/folders')->assertOk()->assertJsonCount(0);
    }
}
