<?php

namespace Database\Factories;

use App\Models\MailFolder;
use App\Models\MailMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MailMessage> */
class MailMessageFactory extends Factory
{
    protected $model = MailMessage::class;

    public function definition(): array
    {
        $messageId = fake()->uuid().'@example.test';

        return [
            'mail_folder_id' => MailFolder::factory(),
            // Keep the account consistent with the folder's account.
            'mail_account_id' => fn (array $attrs) => MailFolder::find($attrs['mail_folder_id'])->mail_account_id,
            'uid' => fake()->unique()->numberBetween(1, 1_000_000),
            'message_id' => $messageId,
            'in_reply_to' => null,
            'references' => [],
            'thread_key' => $messageId,
            'subject' => fake()->sentence(3),
            'from_email' => fake()->safeEmail(),
            'from_name' => fake()->name(),
            'to' => [],
            'cc' => [],
            'date' => now(),
            'flags' => [],
            'is_seen' => false,
            'is_flagged' => false,
            'is_answered' => false,
            'is_draft' => false,
            'has_attachments' => false,
            'size' => 1000,
            'snippet' => null,
        ];
    }
}
