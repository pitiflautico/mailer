<?php

namespace Database\Factories;

use App\Models\MailAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MailAccount> */
class MailAccountFactory extends Factory
{
    protected $model = MailAccount::class;

    public function definition(): array
    {
        return [
            'user_id' => fn () => User::create([
                'name' => fake()->name(),
                'email' => fake()->unique()->safeEmail(),
                'password' => 'secret-password',
                'is_active' => true,
            ])->id,
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'incoming_driver' => 'imap',
            'incoming_config' => ['host' => 'imap.example.test', 'port' => 993, 'encryption' => 'ssl', 'username' => 'u', 'password' => 'p'],
            'outgoing_driver' => 'smtp',
            'outgoing_config' => ['host' => 'smtp.example.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'u', 'password' => 'p'],
            'color' => null,
        ];
    }
}
