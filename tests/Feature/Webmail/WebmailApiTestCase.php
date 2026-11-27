<?php

namespace Tests\Feature\Webmail;

use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\MailMessage;
use App\Models\User;
use App\Webmail\Data\FolderRole;
use App\Webmail\MailConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Webmail\Fakes\FakeConnector;
use Tests\Feature\Webmail\Fakes\FakeSender;
use Tests\Feature\Webmail\Fakes\FakeStore;
use Tests\TestCase;

abstract class WebmailApiTestCase extends TestCase
{
    use RefreshDatabase;

    protected FakeStore $store;

    protected FakeSender $sender;

    protected User $user;

    protected MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new FakeStore;
        $this->sender = new FakeSender;
        $this->app->instance(MailConnector::class, new FakeConnector($this->store, $this->sender));

        $this->user = User::create(['name' => 'Ana', 'email' => 'ana@example.com', 'password' => 'secret-password', 'is_active' => true]);
        $this->account = MailAccount::factory()->create(['user_id' => $this->user->id, 'email' => 'ana@acme.test', 'name' => 'Ana Pérez']);
    }

    protected function folder(FolderRole|string|null $role, ?MailAccount $account = null, array $attrs = []): MailFolder
    {
        $account ??= $this->account;
        if ($role instanceof FolderRole) {
            return MailFolder::factory()->role($role)->create(['mail_account_id' => $account->id, ...$attrs]);
        }

        return MailFolder::factory()->create(['mail_account_id' => $account->id, 'path' => $role ?? 'Label', 'name' => $role ?? 'Label', ...$attrs]);
    }

    protected function message(MailFolder $folder, array $attrs = []): MailMessage
    {
        return MailMessage::factory()->create(['mail_folder_id' => $folder->id, 'mail_account_id' => $folder->mail_account_id, ...$attrs]);
    }

    protected function otherUserMessage(): MailMessage
    {
        $other = MailAccount::factory()->create();
        $folder = $this->folder(FolderRole::Inbox, $other);

        return $this->message($folder);
    }
}
