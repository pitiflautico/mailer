<?php

namespace Tests\Feature\Webmail\Fakes;

use App\Models\MailAccount;
use App\Webmail\Contracts\MailSender;
use App\Webmail\Contracts\MailStore;
use App\Webmail\MailConnector;

/** Hands out one shared fake store/sender regardless of the account. */
class FakeConnector extends MailConnector
{
    public function __construct(public FakeStore $fakeStore, public FakeSender $fakeSender) {}

    public function store(MailAccount $account): MailStore
    {
        return $this->fakeStore;
    }

    public function sender(MailAccount $account): MailSender
    {
        return $this->fakeSender;
    }
}
