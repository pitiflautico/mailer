<?php

namespace Tests\Feature\Webmail;

use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\MailMessage;
use App\Webmail\Data\FolderRole;
use App\Webmail\Exceptions\ConnectionFailed;
use App\Webmail\Sync\AccountSynchronizer;
use App\Webmail\Sync\SyncAccount;
use App\Webmail\Sync\SyncResult;
use Illuminate\Support\Facades\Cache;
use Tests\Support\WebmailTestCase;

class SyncEngineTest extends WebmailTestCase
{
    private MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->account = $this->makeAccount();
    }

    private function sync(): SyncResult
    {
        return app(AccountSynchronizer::class)->sync($this->account->fresh());
    }

    private function inbox(): MailFolder
    {
        return $this->account->folders()->where('path', 'INBOX')->firstOrFail();
    }

    public function test_first_sync_creates_folders_and_messages(): void
    {
        $this->remote->addFolder('Sent', FolderRole::Sent);
        $this->remote->addFolder('Noselect', null, ['\\Noselect']);
        $this->remote->deliver('INBOX', 'Uno', flags: ['\\Seen']);
        $this->remote->deliver('INBOX', 'Dos');

        $this->assertSame(SyncResult::Synced, $this->sync());

        $this->assertEqualsCanonicalizing(['INBOX', 'Sent'], $this->account->folders()->pluck('path')->all());
        $this->assertSame(FolderRole::Sent, $this->account->folders()->where('path', 'Sent')->first()->role);

        $inbox = $this->inbox();
        $this->assertSame(2, $inbox->total_count);
        $this->assertSame(1, $inbox->unseen_count);
        $this->assertSame(2, $inbox->last_synced_uid);
        $this->assertSame(3, $inbox->uid_next);
        $this->assertSame(2, $inbox->messages()->count());

        $seen = $inbox->messages()->where('subject', 'Uno')->first();
        $this->assertTrue($seen->is_seen);
        $this->assertSame(['\\Seen'], $seen->flags);
        $this->assertSame('luis@example.com', $seen->from_email);

        $account = $this->account->fresh();
        $this->assertNotNull($account->last_synced_at);
        $this->assertNull($account->last_error);
    }

    public function test_first_sync_only_downloads_the_newest_n(): void
    {
        config(['webmail.sync.initial_messages' => 5, 'webmail.sync.batch_size' => 2, 'webmail.sync.snippets_per_pass' => 0]);

        for ($i = 1; $i <= 20; $i++) {
            $this->remote->deliver('INBOX', "Msg {$i}");
        }

        $this->sync();

        $uids = $this->inbox()->messages()->orderBy('uid')->pluck('uid')->all();
        $this->assertSame([16, 17, 18, 19, 20], $uids);
        $this->assertSame(20, $this->inbox()->total_count, 'counts come from the server, not the cache');

        // Batches of 2 were used, advancing last_synced_uid.
        $afters = array_map(fn ($c) => $c[2], $this->remote->callsTo('summariesAfter'));
        $this->assertSame([15, 17, 19], $afters);
    }

    public function test_incremental_sync_only_fetches_new_messages(): void
    {
        $this->remote->deliver('INBOX', 'Uno');
        $this->sync();

        $this->remote->calls = [];
        $this->remote->deliver('INBOX', 'Dos');
        $this->sync();

        $afters = array_map(fn ($c) => $c[2], $this->remote->callsTo('summariesAfter'));
        $this->assertSame([1], $afters);
        $this->assertSame(['Uno', 'Dos'], $this->inbox()->messages()->orderBy('uid')->pluck('subject')->all());
    }

    public function test_sync_is_idempotent(): void
    {
        $this->remote->deliver('INBOX', 'Uno');
        $this->sync();
        $this->sync();

        $this->assertSame(1, MailMessage::count());
    }

    public function test_uidvalidity_change_wipes_and_resyncs_the_folder(): void
    {
        $this->remote->deliver('INBOX', 'Antes');
        $this->sync();
        $oldId = MailMessage::first()->id;

        $this->remote->changeUidValidity('INBOX');
        $this->remote->deliver('INBOX', 'Despues');
        $this->sync();

        $messages = $this->inbox()->messages()->get();
        $this->assertCount(1, $messages);
        $this->assertSame('Despues', $messages->first()->subject);
        $this->assertNotSame($oldId, $messages->first()->id);
        $this->assertSame(1, $this->inbox()->last_synced_uid);
    }

    public function test_flag_changes_and_expunges_are_detected(): void
    {
        $a = $this->remote->deliver('INBOX', 'A');
        $b = $this->remote->deliver('INBOX', 'B');
        $c = $this->remote->deliver('INBOX', 'C');
        $this->sync();

        $this->remote->setFlags('INBOX', $a, ['\\Seen', '\\Flagged', '\\Answered']);
        $this->remote->removeRemotely('INBOX', $b);
        $this->sync();

        $a = $this->inbox()->messages()->where('uid', $a)->first();
        $this->assertTrue($a->is_seen);
        $this->assertTrue($a->is_flagged);
        $this->assertTrue($a->is_answered);
        $this->assertFalse($a->is_draft);
        $this->assertNull($this->inbox()->messages()->where('uid', $b)->first());
        $this->assertNotNull($this->inbox()->messages()->where('uid', $c)->first());
        $this->assertSame(2, $this->inbox()->total_count);
    }

    public function test_flag_removal_is_detected(): void
    {
        $a = $this->remote->deliver('INBOX', 'A', flags: ['\\Seen']);
        $this->sync();

        $this->remote->setFlags('INBOX', $a, []);
        $this->sync();

        $this->assertFalse(MailMessage::first()->is_seen);
    }

    public function test_expunge_older_than_the_window_is_caught_by_the_count_check(): void
    {
        config(['webmail.sync.flag_window' => 2]);

        $uids = [];
        for ($i = 1; $i <= 6; $i++) {
            $uids[] = $this->remote->deliver('INBOX', "M{$i}");
        }
        $this->sync();

        $this->remote->removeRemotely('INBOX', 1);
        $this->sync();

        $this->assertSame(5, MailMessage::count());
        $this->assertNull(MailMessage::where('uid', 1)->first());
    }

    public function test_folder_list_is_kept_in_sync(): void
    {
        $this->remote->addFolder('Work');
        $this->remote->addFolder('Old');
        $this->remote->deliver('Old', 'Bye');
        $this->sync();
        $this->assertCount(3, $this->account->folders);

        $this->remote->deleteFolder('Old');
        $this->remote->addFolder('Newer');
        $this->sync();

        $this->assertEqualsCanonicalizing(['INBOX', 'Work', 'Newer'], $this->account->folders()->pluck('path')->all());
        $this->assertSame(0, MailMessage::count(), 'messages of a deleted folder are removed');
    }

    public function test_renamed_folder_keeps_its_cached_messages(): void
    {
        $this->remote->addFolder('Proyectos');
        $this->remote->deliver('Proyectos', 'Plan');
        $this->sync();
        $folderId = $this->account->folders()->where('path', 'Proyectos')->value('id');

        $this->remote->renameFolder('Proyectos', 'Proyectos 2026');
        $this->remote->calls = [];
        $this->sync();

        $folder = $this->account->folders()->where('path', 'Proyectos 2026')->first();
        $this->assertSame($folderId, $folder->id);
        $this->assertSame(1, $folder->messages()->count());
        $this->assertNull($this->account->folders()->where('path', 'Proyectos')->first());
    }

    public function test_threads_use_the_root_reference(): void
    {
        $this->remote->addFolder('Sent', FolderRole::Sent);
        $this->remote->deliver('INBOX', 'Plan', messageId: 'root@x');
        $this->remote->deliver('Sent', 'Re: Plan', messageId: 'r1@x', inReplyTo: 'root@x', references: ['root@x']);
        $this->remote->deliver('INBOX', 'Re: Re: Plan', messageId: 'r2@x', inReplyTo: 'r1@x', references: ['root@x', 'r1@x']);
        $this->remote->deliver('INBOX', 'Otro', messageId: 'other@x');
        $this->remote->deliver('INBOX', 'Sin id', messageId: '');
        $this->sync();

        $keys = MailMessage::orderBy('id')->pluck('thread_key', 'subject');
        $this->assertSame('root@x', $keys['Plan']);
        $this->assertSame('root@x', $keys['Re: Plan'], 'threads cross folders');
        $this->assertSame('root@x', $keys['Re: Re: Plan']);
        $this->assertSame('other@x', $keys['Otro']);
        $this->assertMatchesRegularExpression('/^uid:\d+:\d+$/', $keys['Sin id']);
    }

    public function test_in_reply_to_is_the_root_when_there_are_no_references(): void
    {
        $this->remote->deliver('INBOX', 'Re', messageId: 'c@x', inReplyTo: 'p@x');
        $this->sync();

        $this->assertSame('p@x', MailMessage::first()->thread_key);
    }

    public function test_a_late_parent_joins_the_thread_of_its_children(): void
    {
        // Children cached first (parent arrives in a later pass / another folder).
        $this->remote->deliver('INBOX', 'Re: Plan', messageId: 'child@x', inReplyTo: 'parent@x', references: ['root@x', 'parent@x']);
        $this->remote->deliver('INBOX', 'Orphan reply', messageId: 'o@x', inReplyTo: 'parent@x');
        $this->sync();

        $this->assertSame('root@x', MailMessage::where('message_id', 'child@x')->value('thread_key'));
        $this->assertSame('parent@x', MailMessage::where('message_id', 'o@x')->value('thread_key'));

        // The parent itself references nothing, but it is listed in child's References.
        $this->remote->deliver('INBOX', 'Plan', messageId: 'parent@x');
        $this->sync();

        $this->assertSame('root@x', MailMessage::where('message_id', 'parent@x')->value('thread_key'));
        $this->assertSame('root@x', MailMessage::where('message_id', 'o@x')->value('thread_key'), 'rows rooted at the parent are re-keyed');
    }

    public function test_a_late_root_adopts_children_keyed_on_it(): void
    {
        $this->remote->deliver('INBOX', 'Re: Plan', messageId: 'c@x', inReplyTo: 'root@x');
        $this->sync();
        $this->remote->deliver('INBOX', 'Plan', messageId: 'root@x');
        $this->sync();

        $this->assertSame(['root@x'], MailMessage::pluck('thread_key')->unique()->values()->all());
    }

    public function test_snippets_are_filled_within_the_per_pass_budget(): void
    {
        config(['webmail.sync.snippets_per_pass' => 2]);

        $this->remote->deliver('INBOX', 'Texto', text: "Hola   Ana,\n\nTe escribo para quedar.");
        $this->remote->deliver('INBOX', 'Html', text: null, html: '<style>p{}</style><p>Hola &amp; <b>adiós</b></p>');
        $this->remote->deliver('INBOX', 'Sin snippet aun');
        $this->remote->deliver('INBOX', 'Grande', size: 99_000_000);
        $this->sync();

        $this->assertCount(2, $this->remote->callsTo('message'));
        $this->assertNull(MailMessage::where('subject', 'Grande')->value('snippet'));

        $this->sync();
        $this->assertSame('Hola Ana, Te escribo para quedar.', MailMessage::where('subject', 'Texto')->value('snippet'));
        $this->assertSame('Hola & adiós', MailMessage::where('subject', 'Html')->value('snippet'));
        $this->assertNotNull(MailMessage::where('subject', 'Sin snippet aun')->value('snippet'));
    }

    public function test_connection_error_is_stored_and_does_not_throw(): void
    {
        $this->remote->deliver('INBOX', 'Uno');
        $this->sync();
        $syncedAt = $this->account->fresh()->last_synced_at;

        $this->remote->failure = ConnectionFailed::because('Contraseña incorrecta');
        $this->assertSame(SyncResult::Failed, $this->sync());

        $account = $this->account->fresh();
        $this->assertSame('Contraseña incorrecta', $account->last_error);
        $this->assertEquals($syncedAt, $account->last_synced_at);
        $this->assertSame(1, MailMessage::count(), 'cache is kept while the server is down');

        $this->remote->failure = null;
        $this->assertSame(SyncResult::Synced, $this->sync());
        $this->assertNull($this->account->fresh()->last_error);
    }

    public function test_one_failing_folder_does_not_block_the_others(): void
    {
        $this->remote->addFolder('Broken');
        $this->remote->folderFailures['Broken'] = ConnectionFailed::because('boom');
        $this->remote->deliver('INBOX', 'Uno');

        $this->assertSame(SyncResult::Failed, $this->sync());
        $this->assertSame(1, MailMessage::count());
        $this->assertStringContainsString('Broken: boom', $this->account->fresh()->last_error);
    }

    public function test_unexpected_errors_are_recorded_without_breaking_the_caller(): void
    {
        $this->remote->deliver('INBOX', 'Uno');
        $broken = new class extends \Tests\Support\FakeMailStore
        {
            public function folders(): array
            {
                throw new \LogicException('bug');
            }
        };
        $this->useStore($broken);

        $this->assertSame(SyncResult::Failed, $this->sync());
        $this->assertSame('Error interno al sincronizar la cuenta.', $this->account->fresh()->last_error);
    }

    public function test_overlapping_syncs_are_refused(): void
    {
        $lock = Cache::lock("webmail:sync:{$this->account->id}", 60);
        $this->assertTrue($lock->get());

        $this->assertSame(SyncResult::Busy, $this->sync());
        $lock->release();
        $this->assertSame(SyncResult::Synced, $this->sync());
    }

    public function test_command_and_job_sync_accounts(): void
    {
        $this->remote->deliver('INBOX', 'Uno');
        $other = $this->makeAccount($this->account->user, 'otra@local.test');

        $this->artisan('webmail:sync', ['account' => $this->account->id, '--now' => true])->assertSuccessful();
        $this->assertSame(1, MailMessage::where('mail_account_id', $this->account->id)->count());
        $this->assertSame(0, MailMessage::where('mail_account_id', $other->id)->count());

        // QUEUE_CONNECTION=sync in tests: dispatching runs the job inline.
        $this->artisan('webmail:sync')->assertSuccessful();
        $this->assertSame(1, MailMessage::where('mail_account_id', $other->id)->count());
        $this->assertNotNull($other->fresh()->last_synced_at);
    }

    public function test_job_is_unique_per_account(): void
    {
        $job = new SyncAccount($this->account);

        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldBeUnique::class, $job);
        $this->assertSame((string) $this->account->id, $job->uniqueId());
        $this->assertGreaterThan(0, $job->timeout);
    }
}
