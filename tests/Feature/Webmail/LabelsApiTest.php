<?php

namespace Tests\Feature\Webmail;

use App\Models\MailFolder;
use App\Webmail\Data\FolderRole;

class LabelsApiTest extends WebmailApiTestCase
{
    public function test_create_rename_delete_label(): void
    {
        $res = $this->actingAs($this->user)->postJson('/mail/api/labels', ['account_id' => $this->account->id, 'name' => 'Clientes'])
            ->assertCreated()->assertJsonPath('role', null)->assertJsonPath('name', 'Clientes');
        $id = $res->json('id');
        $this->assertSame([['Clientes']], $this->store->callsTo('createFolder'));

        $this->actingAs($this->user)->patchJson("/mail/api/labels/{$id}", ['name' => 'VIP'])->assertOk()->assertJsonPath('path', 'VIP');
        $this->assertSame([['Clientes', 'VIP']], $this->store->callsTo('renameFolder'));

        $this->actingAs($this->user)->deleteJson("/mail/api/labels/{$id}")->assertOk();
        $this->assertSame([['VIP']], $this->store->callsTo('deleteFolder'));
        $this->assertNull(MailFolder::find($id));
    }

    public function test_system_folders_cannot_be_renamed_or_deleted(): void
    {
        $inbox = $this->folder(FolderRole::Inbox);

        $this->actingAs($this->user)->patchJson("/mail/api/labels/{$inbox->id}", ['name' => 'X'])->assertStatus(422);
        $this->actingAs($this->user)->deleteJson("/mail/api/labels/{$inbox->id}")->assertStatus(422);
        $this->assertSame([], $this->store->calls);
    }

    public function test_reserved_duplicate_and_invalid_names_are_rejected(): void
    {
        $this->folder('Work');
        foreach (['Trash', 'work', 'a/b', "x\r\ny", ''] as $name) {
            $this->actingAs($this->user)->postJson('/mail/api/labels', ['account_id' => $this->account->id, 'name' => $name])
                ->assertStatus(422);
        }
        $this->assertSame([], $this->store->calls);
    }

    public function test_other_users_labels_are_not_found(): void
    {
        $foreign = $this->otherUserMessage()->folder;
        $foreign->update(['role' => null]);

        $this->actingAs($this->user)->patchJson("/mail/api/labels/{$foreign->id}", ['name' => 'X'])->assertNotFound();
        $this->actingAs($this->user)->deleteJson("/mail/api/labels/{$foreign->id}")->assertNotFound();
    }

    public function test_remote_failure_keeps_cache(): void
    {
        $this->store->failOn = ['createFolder'];

        $this->actingAs($this->user)->postJson('/mail/api/labels', ['account_id' => $this->account->id, 'name' => 'Nueva'])->assertStatus(502);
        $this->assertSame(0, $this->account->folders()->count());
    }
}
