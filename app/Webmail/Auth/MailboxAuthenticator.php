<?php

namespace App\Webmail\Auth;

use App\Models\Mailbox;
use App\Models\User;
use App\Webmail\MailcoreAccountLinker;
use App\Webmail\WebmailAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sign-in with a Nebulio mailbox: the same address and password the owner
 * uses for IMAP/SMTP, checked against the hash Dovecot reads
 * (mailboxes.password, "{ARGON2ID}$argon2id$..."). On success the mailbox
 * gets its own PiT user and its account linked through the master user.
 */
class MailboxAuthenticator
{
    public function __construct(
        private readonly WebmailAccess $access,
        private readonly MailcoreAccountLinker $linker,
    ) {}

    /**
     * @return User|null null when the address/password do not match a mailbox
     *
     * @throws WebmailAccessDenied when the password is right but access is off
     */
    public function attempt(string $email, string $password): ?User
    {
        $mailbox = Mailbox::query()->where('email', Str::lower(trim($email)))->first();

        if ($mailbox === null || ! $this->passwordMatches($password, $mailbox->getRawOriginal('password'))) {
            return null;
        }

        if (! $this->access->mailboxGrantsAccess($mailbox)) {
            throw new WebmailAccessDenied;
        }

        $user = $this->userFor($mailbox);

        if ($user === null || ! $user->is_active) {
            throw new WebmailAccessDenied;
        }

        $this->linker->link($user, $mailbox, verify: false);

        return $user;
    }

    private function userFor(Mailbox $mailbox): ?User
    {
        return DB::transaction(function () use ($mailbox) {
            $user = User::query()->where('mailbox_id', $mailbox->id)->first();

            if ($user !== null) {
                return $user;
            }

            // Never let a mailbox password take over an existing PiT user (it
            // could be an admin who happens to use the same address).
            if (User::query()->where('email', $mailbox->email)->exists()) {
                Log::warning('Webmail: mailbox sign-in refused, a PiT user already uses this address', ['mailbox_id' => $mailbox->id]);

                return null;
            }

            $user = new User([
                'name' => $mailbox->email,
                'email' => $mailbox->email,
                'password' => Str::random(64), // unusable: mailbox users sign in with the mailbox password
                'is_active' => true,
            ]);
            $user->mailbox_id = $mailbox->id;
            $user->save();

            return $user;
        });
    }

    /** Dovecot-style hash: optional "{SCHEME}" prefix, then a PHP-verifiable hash. */
    private function passwordMatches(string $plain, ?string $stored): bool
    {
        if ($stored === null || $stored === '') {
            return false;
        }

        $hash = preg_replace('/^\{[A-Z0-9._-]+\}/i', '', $stored);

        if (password_get_info($hash)['algo'] === null) {
            return false; // plaintext or a scheme PHP cannot verify: refuse
        }

        return password_verify($plain, $hash);
    }
}
