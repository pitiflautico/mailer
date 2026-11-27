<?php

namespace App\Webmail\Data;

/** Special-use folder roles (RFC 6154) plus the inbox. */
enum FolderRole: string
{
    case Inbox = 'inbox';
    case Sent = 'sent';
    case Drafts = 'drafts';
    case Trash = 'trash';
    case Junk = 'junk';
    case Archive = 'archive';
    case All = 'all';
    case Flagged = 'flagged';

    public static function fromSpecialUse(string $flag): ?self
    {
        return match (strtolower(ltrim($flag, '\\'))) {
            'sent' => self::Sent,
            'drafts' => self::Drafts,
            'trash' => self::Trash,
            'junk' => self::Junk,
            'archive' => self::Archive,
            'all' => self::All,
            'flagged' => self::Flagged,
            default => null,
        };
    }

    /** Fallback for servers without SPECIAL-USE: guess by common folder names. */
    public static function guessFromName(string $name): ?self
    {
        return match (strtolower($name)) {
            'inbox' => self::Inbox,
            'sent', 'sent items', 'sent messages', 'enviados' => self::Sent,
            'drafts', 'borradores' => self::Drafts,
            'trash', 'deleted', 'deleted items', 'deleted messages', 'papelera' => self::Trash,
            'junk', 'spam', 'correo no deseado' => self::Junk,
            'archive', 'archivo' => self::Archive,
            default => null,
        };
    }
}
