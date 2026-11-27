<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Cached message header row. (mail_folder_id, uid) identifies it remotely. */
class MailMessage extends Model
{
    use HasFactory;

    protected $fillable = [
        'mail_account_id', 'uid', 'message_id', 'in_reply_to', 'references', 'thread_key',
        'subject', 'from_email', 'from_name', 'to', 'cc', 'date', 'flags',
        'is_seen', 'is_flagged', 'is_answered', 'is_draft', 'has_attachments', 'size', 'snippet',
    ];

    protected function casts(): array
    {
        return [
            'uid' => 'integer',
            'references' => 'array',
            'to' => 'array',
            'cc' => 'array',
            'flags' => 'array',
            'date' => 'datetime',
            'is_seen' => 'boolean',
            'is_flagged' => 'boolean',
            'is_answered' => 'boolean',
            'is_draft' => 'boolean',
            'has_attachments' => 'boolean',
            'size' => 'integer',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class, 'mail_account_id');
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(MailFolder::class, 'mail_folder_id');
    }
}
