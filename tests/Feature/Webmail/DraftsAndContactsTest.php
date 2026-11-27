<?php

namespace Tests\Feature\Webmail;

use App\Models\MailMessage;
use App\Webmail\Data\FolderRole;

class DraftsAndContactsTest extends WebmailApiTestCase
{
    private function saveDraft(array $data = [])
    {
        return $this->actingAs($this->user)->postJson('/mail/api/drafts', [
            'account_id' => $this->account->id, 'to' => ['luis@example.com'], 'subject' => 'Borrador', 'html' => '<p>Hola</p>', ...$data,
        ]);
    }

    public function test_create_draft_appends_with_flags_and_caches_row(): void
    {
        $drafts = $this->folder(FolderRole::Drafts);

        $res = $this->saveDraft()->assertOk()->assertJson(['uid' => 500, 'warning' => null]);

        [$append] = $this->store->callsTo('append');
        $this->assertSame('Drafts', $append[0]);
        $this->assertSame(['\\Draft', '\\Seen'], $append[2]);
        $this->assertStringContainsString('Subject: Borrador', $append[1]);

        $row = MailMessage::find($res->json('id'));
        $this->assertTrue($row->is_draft);
        $this->assertSame(500, $row->uid);
        $this->assertSame($drafts->id, $row->mail_folder_id);
        $this->assertSame(1, $drafts->fresh()->total_count);
    }

    public function test_draft_may_have_no_recipients(): void
    {
        $this->saveDraft(['to' => []])->assertOk();
    }

    public function test_update_appends_new_version_then_expunges_old(): void
    {
        $drafts = $this->folder(FolderRole::Drafts, attrs: ['total_count' => 1]);
        $old = $this->message($drafts, ['uid' => 77, 'is_draft' => true]);

        $this->saveDraft(['draft_id' => $old->id, 'subject' => 'v2'])->assertOk();

        $this->assertSame(['append', 'expunge'], array_column($this->store->calls, 0));
        $this->assertSame([['Drafts', [77]]], $this->store->callsTo('expunge'));
        $this->assertNull(MailMessage::find($old->id));
        $this->assertSame(1, $drafts->fresh()->total_count);
    }

    public function test_failed_append_keeps_the_old_draft(): void
    {
        $drafts = $this->folder(FolderRole::Drafts);
        $old = $this->message($drafts, ['uid' => 77, 'is_draft' => true]);
        $this->store->failOn = ['append'];

        $this->saveDraft(['draft_id' => $old->id])->assertStatus(502);
        $this->assertNotNull(MailMessage::find($old->id));
        $this->assertSame([], $this->store->callsTo('expunge'));
    }

    public function test_without_uidplus_the_id_is_null(): void
    {
        $this->folder(FolderRole::Drafts);
        $this->store->appendUid = null;

        $this->saveDraft()->assertOk()->assertJson(['id' => null, 'uid' => null]);
    }

    public function test_delete_draft(): void
    {
        $drafts = $this->folder(FolderRole::Drafts, attrs: ['total_count' => 1]);
        $d = $this->message($drafts, ['uid' => 3, 'is_draft' => true]);

        $this->actingAs($this->user)->deleteJson("/mail/api/drafts/{$d->id}")->assertOk();

        $this->assertSame([['Drafts', [3]]], $this->store->callsTo('expunge'));
        $this->assertNull(MailMessage::find($d->id));
    }

    public function test_cannot_delete_non_drafts_or_foreign_drafts(): void
    {
        $inboxMsg = $this->message($this->folder(FolderRole::Inbox));
        $foreign = $this->otherUserMessage();

        $this->actingAs($this->user)->deleteJson("/mail/api/drafts/{$inboxMsg->id}")->assertNotFound();
        $this->actingAs($this->user)->deleteJson("/mail/api/drafts/{$foreign->id}")->assertNotFound();
        $this->assertSame([], $this->store->calls);
    }

    public function test_draft_header_injection_rejected(): void
    {
        $this->saveDraft(['subject' => "x\r\nBcc: a@b.c"])->assertStatus(422);
    }

    public function test_contacts_ranked_by_frequency_and_filtered(): void
    {
        $inbox = $this->folder(FolderRole::Inbox);
        foreach (range(1, 3) as $i) {
            $this->message($inbox, ['from_email' => 'frecuente@x.test', 'from_name' => 'Fran Frecuente', 'to' => [['email' => 'ana@acme.test', 'name' => 'Ana']]]);
        }
        $this->message($inbox, ['from_email' => 'raro@x.test', 'from_name' => 'Rara', 'cc' => [['email' => 'fran2@x.test', 'name' => 'Fran Dos']]]);
        $foreign = $this->otherUserMessage();
        $foreign->update(['from_email' => 'secreto@otro.test']);

        $all = $this->actingAs($this->user)->getJson('/mail/api/contacts')->assertOk()->json();
        $this->assertSame('frecuente@x.test', $all[0]['email']);
        $this->assertSame('Fran Frecuente', $all[0]['name']);
        $this->assertNotContains('ana@acme.test', array_column($all, 'email'), 'own address excluded');
        $this->assertNotContains('secreto@otro.test', array_column($all, 'email'), 'other users data excluded');

        $fran = $this->actingAs($this->user)->getJson('/mail/api/contacts?q=fran')->json();
        $this->assertSame(['frecuente@x.test', 'fran2@x.test'], array_column($fran, 'email'));
    }

    public function test_contacts_limited_to_ten(): void
    {
        $inbox = $this->folder(FolderRole::Inbox);
        foreach (range(1, 15) as $i) {
            $this->message($inbox, ['from_email' => "c{$i}@x.test"]);
        }

        $this->assertCount(10, $this->actingAs($this->user)->getJson('/mail/api/contacts')->json());
    }
}
