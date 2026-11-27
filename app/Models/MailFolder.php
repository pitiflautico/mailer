<?php

namespace App\Models;

use App\Webmail\Data\FolderRole;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Cached remote folder. A folder without a role is a user label. */
class MailFolder extends Model
{
    use HasFactory;

    protected $fillable = [
        'path', 'name', 'delimiter', 'role', 'uid_validity', 'uid_next',
        'last_synced_uid', 'total_count', 'unseen_count', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'role' => FolderRole::class,
            'uid_validity' => 'integer',
            'uid_next' => 'integer',
            'last_synced_uid' => 'integer',
            'total_count' => 'integer',
            'unseen_count' => 'integer',
            'synced_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class, 'mail_account_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(MailMessage::class);
    }

    public function isLabel(): bool
    {
        return $this->role === null;
    }
}
