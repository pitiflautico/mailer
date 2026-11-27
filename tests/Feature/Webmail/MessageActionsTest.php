<?php

namespace Tests\Feature\Webmail;

use App\Models\MailMessage;
use App\Models\User;
use App\Webmail\Data\FolderInfo;
use App\Webmail\Data\FolderRole;
use Illuminate\Support\Facades\Gate;

class MessageActionsTest extends WebmailApiTestCase
{
    private function act(array $ids, string $action, array $extra = [])
    {
        return $this->actingAs($this->user)->postJson('/mail/api/messages/actions', ['ids' => $ids, 'action' => $action, ...$extra]);
    }

    public function test_guests_are_rejected(): void
    {
        $this->postJson('/mail/api/messages/actions', ['ids' => [1], 'action' => 'read'])->assertUnauthorized();
    }

    public function test_read_marks_seen_remotely_and_in_cache_and_adjusts_unseen(): void
    {
        $inbox = $this->folder(FolderRole::Inbox, attrs: ['unseen_count' => 2, 'total_count' => 2]);
        $a = $this->message($inbox, ['uid' => 10]);
        $b = $this->message($inbox, ['uid' => 11]);

        $this->act([$a->id, $b->id], 'read')->assertOk()->assertJson(['affected' => 2]);

        $this->assertSame([['INBOX', [10, 11], ['\\Seen']]], $this->store->callsTo('addFlags'));
        $this->assertTrue($a->fresh()->is_seen);
        $this->assertContains('\\Seen', $a->fresh()->flags);
        $this->assertSame(0, $inbox->fresh()->unseen_count);
    }

    public function test_unread_star_unstar(): void
    {
        $inbox = $this->folder(FolderRole::Inbox, attrs: ['unseen_count' => 0]);
        $m = $this->message($inbox, ['uid' => 5, 'is_seen' => true, 'flags' => ['\\Seen', '\\Flagged'], 'is_flagged' => true]);

        $this->act([$m->id], 'unread')->assertOk();
        $this->assertFalse($m->fresh()->is_seen);
        $this->assertSame(1, $inbox->fresh()->unseen_count);
        $this->assertSame([['INBOX', [5], ['\\Seen']]], $this->store->callsTo('removeFlags'));

        $this->act([$m->id], 'unstar')->assertOk();
        $this->assertFalse($m->fresh()->is_flagged);

        $this->act([$m->id], 'star')->assertOk();
        $this->assertTrue($m->fresh()->is_flagged);
    }

    public function test_one_remote_call_per_folder_group(): void
    {
        $inbox = $this->folder(FolderRole::Inbox);
        $other = $this->folder('Work');
        $a = $this->message($inbox, ['uid' => 1]);
        $b = $this->message($inbox, ['uid' => 2]);
        $c = $this->message($other, ['uid' => 3]);

        $this->act([$a->id, $b->id, $c->id], 'star')->assertOk();

        $calls = $this->store->callsTo('addFlags');
        $this->assertCount(2, $calls);
        $this->assertContains(['INBOX', [1, 2], ['\\Flagged']], $calls);
        $this->assertContains(['Work', [3], ['\\Flagged']], $calls);
    }

    public function test_archive_moves_and_drops_cache_row_and_adjusts_counters(): void
    {
        $inbox = $this->folder(FolderRole::Inbox, attrs: ['total_count' => 5, 'unseen_count' => 3]);
        $archive = $this->folder(FolderRole::Archive, attrs: ['total_count' => 1, 'unseen_count' => 0]);
        $m = $this->message($inbox, ['uid' => 7, 'is_seen' => false]);

        $this->act([$m->id], 'archive')->assertOk();

        $this->assertSame([['INBOX', [7], 'Archive']], $this->store->callsTo('move'));
        $this->assertNull(MailMessage::find($m->id));
        $this->assertSame([4, 2], [$inbox->fresh()->total_count, $inbox->fresh()->unseen_count]);
        $this->assertSame([2, 1], [$archive->fresh()->total_count, $archive->fresh()->unseen_count]);
    }

    public function test_archive_creates_missing_archive_folder_remotely_and_in_cache(): void
    {
        $inbox = $this->folder(FolderRole::Inbox);
        $m = $this->message($inbox, ['uid' => 7]);

        $this->act([$m->id], 'archive')->assertOk();

        $this->assertSame([['Archive']], $this->store->callsTo('createFolder'));
        $this->assertSame([['INBOX', [7], 'Archive']], $this->store->callsTo('move'));
        $folder = $this->account->folders()->where('path', 'Archive')->first();
        $this->assertSame(FolderRole::Archive, $folder->role);
    }

    public function test_archive_reuses_remote_folder_the_sync_has_not_cached_yet(): void
    {
        $this->store->remoteFolders = [new FolderInfo('Archivo', 'Archivo', '/', FolderRole::Archive)];
        $m = $this->message($this->folder(FolderRole::Inbox), ['uid' => 7]);

        $this->act([$m->id], 'archive')->assertOk();

        $this->assertSame([], $this->store->callsTo('createFolder'));
        $this->assertSame([['INBOX', [7], 'Archivo']], $this->store->callsTo('move'));
    }

    public function test_trash_spam_and_not_spam_use_role_folders(): void
    {
        $inbox = $this->folder(FolderRole::Inbox);
        $this->folder(FolderRole::Trash);
        $junk = $this->folder(FolderRole::Junk);
        $m = $this->message($inbox, ['uid' => 1]);
        $this->act([$m->id], 'trash')->assertOk();

        $m2 = $this->message($inbox, ['uid' => 2]);
        $this->act([$m2->id], 'spam')->assertOk();

        $m3 = $this->message($junk, ['uid' => 3]);
        $this->act([$m3->id], 'not_spam')->assertOk();

        $this->assertSame([['INBOX', [1], 'Trash'], ['INBOX', [2], 'Junk'], ['Junk', [3], 'INBOX']], $this->store->callsTo('move'));
    }

    public function test_move_requires_target_in_same_account(): void
    {
        $inbox = $this->folder(FolderRole::Inbox);
        $m = $this->message($inbox);
        $foreign = $this->otherUserMessage()->folder;

        $this->act([$m->id], 'move')->assertStatus(422);
        $this->act([$m->id], 'move', ['target_folder_id' => $foreign->id])->assertNotFound();
        $this->assertSame([], $this->store->callsTo('move'));
    }

    public function test_move_to_explicit_folder(): void
    {
        $inbox = $this->folder(FolderRole::Inbox);
        $work = $this->folder('Work');
        $m = $this->message($inbox, ['uid' => 9]);

        $this->act([$m->id], 'move', ['target_folder_id' => $work->id])->assertOk();
        $this->assertSame([['INBOX', [9], 'Work']], $this->store->callsTo('move'));
    }

    public function test_delete_forever_only_from_trash_or_junk(): void
    {
        $inbox = $this->folder(FolderRole::Inbox);
        $trash = $this->folder(FolderRole::Trash, attrs: ['total_count' => 1]);
        $inboxMsg = $this->message($inbox, ['uid' => 1]);
        $trashMsg = $this->message($trash, ['uid' => 2]);

        $this->act([$inboxMsg->id], 'delete_forever')->assertStatus(422);
        $this->act([$inboxMsg->id, $trashMsg->id], 'delete_forever')->assertStatus(422);
        $this->assertSame([], $this->store->callsTo('expunge'));

        $this->act([$trashMsg->id], 'delete_forever')->assertOk();
        $this->assertSame([['Trash', [2]]], $this->store->callsTo('expunge'));
        $this->assertNull(MailMessage::find($trashMsg->id));
        $this->assertSame(0, $trash->fresh()->total_count);
    }

    public function test_label_copies_and_unlabel_expunges_copy_by_message_id(): void
    {
        $inbox = $this->folder(FolderRole::Inbox);
        $label = $this->folder('Clientes');
        $m = $this->message($inbox, ['uid' => 4, 'message_id' => 'abc@x']);

        $this->act([$m->id], 'label', ['target_folder_id' => $label->id])->assertOk();
        $this->assertSame([['INBOX', [4], 'Clientes']], $this->store->callsTo('copy'));
        $this->assertNotNull(MailMessage::find($m->id));

        // The sync discovers the copy under its own UID.
        $copy = $this->message($label, ['uid' => 88, 'message_id' => 'abc@x']);
        $this->act([$m->id], 'unlabel', ['target_folder_id' => $label->id])->assertOk();

        $this->assertSame([['Clientes', [88]]], $this->store->callsTo('expunge'));
        $this->assertNull(MailMessage::find($copy->id));
        $this->assertNotNull(MailMessage::find($m->id));
    }

    public function test_labels_cannot_target_system_folders(): void
    {
        $inbox = $this->folder(FolderRole::Inbox);
        $m = $this->message($inbox);

        $this->act([$m->id], 'label', ['target_folder_id' => $inbox->id])->assertStatus(422);
    }

    public function test_other_users_messages_are_not_found_and_nothing_happens(): void
    {
        $mine = $this->message($this->folder(FolderRole::Inbox));
        $foreign = $this->otherUserMessage();

        $this->act([$mine->id, $foreign->id], 'trash')->assertNotFound();

        $this->assertSame([], $this->store->calls);
        $this->assertNotNull(MailMessage::find($mine->id));
    }

    public function test_super_admin_gate_does_not_grant_access_to_other_users_mail(): void
    {
        // Same effect as AppServiceProvider's Gate::before for the super_admin role.
        Gate::before(fn () => true);
        $admin = User::create(['name' => 'Root', 'email' => 'root@example.com', 'password' => 'secret-password', 'is_active' => true]);
        $foreign = $this->otherUserMessage();

        $this->actingAs($admin)->postJson('/mail/api/messages/actions', ['ids' => [$foreign->id], 'action' => 'trash'])->assertNotFound();
        $this->actingAs($admin)->postJson('/mail/api/send', [
            'account_id' => $foreign->mail_account_id, 'mode' => 'new', 'to' => ['x@y.test'], 'subject' => 's', 'html' => 'h',
        ])->assertNotFound();
        $this->actingAs($admin)->postJson('/mail/api/labels', ['account_id' => $foreign->mail_account_id, 'name' => 'X'])->assertNotFound();
        $this->assertSame([], $this->store->calls);
        $this->assertSame([], $this->sender->sent);
    }

    public function test_remote_failure_returns_502_and_leaves_cache_untouched(): void
    {
        $inbox = $this->folder(FolderRole::Inbox, attrs: ['total_count' => 3, 'unseen_count' => 1]);
        $this->folder(FolderRole::Trash);
        $m = $this->message($inbox, ['uid' => 1]);
        $this->store->failOn = ['move'];

        $this->act([$m->id], 'trash')->assertStatus(502)->assertJsonPath('message', 'fallo simulado en move');

        $this->assertNotNull(MailMessage::find($m->id));
        $this->assertSame(3, $inbox->fresh()->total_count);
    }

    public function test_remote_failure_on_flags_does_not_change_cache(): void
    {
        $m = $this->message($this->folder(FolderRole::Inbox), ['uid' => 1, 'is_seen' => false]);
        $this->store->failOn = ['addFlags'];

        $this->act([$m->id], 'read')->assertStatus(502);
        $this->assertFalse($m->fresh()->is_seen);
    }

    public function test_validation(): void
    {
        $this->act([], 'read')->assertStatus(422);
        $this->act([1], 'explode')->assertStatus(422);
    }
}
