<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\Mailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Dovecot and Postfix query `mailboxes` by is_active only: deleting a mailbox
 * from the panel (a soft delete) must also switch it off.
 */
class MailboxDeletionTest extends TestCase
{
    use RefreshDatabase;

    private function mailbox(): Mailbox
    {
        $domain = Domain::create(['name' => 'acme.test', 'is_active' => true]);

        return Mailbox::create([
            'domain_id' => $domain->id, 'local_part' => 'ana', 'email' => 'ana@acme.test',
            'password' => 'secret-password', 'quota_mb' => 100, 'is_active' => true, 'can_send' => false,
        ]);
    }

    public function test_soft_deleting_a_mailbox_deactivates_it(): void
    {
        $mailbox = $this->mailbox();

        $mailbox->delete();

        $row = Mailbox::withTrashed()->find($mailbox->id);
        $this->assertNotNull($row->deleted_at);
        $this->assertFalse($row->is_active);
    }

    public function test_restoring_keeps_it_off_until_an_admin_reactivates_it(): void
    {
        $mailbox = $this->mailbox();
        $mailbox->delete();

        $mailbox->restore();

        $this->assertFalse($mailbox->fresh()->is_active);
    }

    public function test_force_delete_removes_the_row(): void
    {
        $mailbox = $this->mailbox();

        $mailbox->forceDelete();

        $this->assertNull(Mailbox::withTrashed()->find($mailbox->id));
    }
}
