<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A mail account connected to the webmail by a user.
 *
 * Deliberately unrelated to App\Models\Mailbox: an account may live on this
 * server, on Gmail, or send through a third-party API. Credentials are
 * encrypted at rest with APP_KEY and never serialized to the frontend.
 */
class MailAccount extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'email',
        'incoming_driver',
        'incoming_config',
        'outgoing_driver',
        'outgoing_config',
        'color',
    ];

    protected $hidden = [
        'incoming_config',
        'outgoing_config',
    ];

    protected function casts(): array
    {
        return [
            'incoming_config' => 'encrypted:array',
            'outgoing_config' => 'encrypted:array',
            'last_synced_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function folders(): HasMany
    {
        return $this->hasMany(MailFolder::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(MailMessage::class);
    }
}
