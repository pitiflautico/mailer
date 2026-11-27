<?php

namespace App\Webmail\Sync;

/** Builds the ~140 character plain-text preview shown in the message list. */
final class Snippet
{
    public const LENGTH = 140;

    public static function from(?string $text, ?string $html): string
    {
        $source = trim((string) $text);

        if ($source === '' && $html !== null) {
            $source = self::htmlToText($html);
        }

        $source = html_entity_decode($source, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $source = (string) preg_replace('/\s+/u', ' ', $source);
        $source = trim((string) preg_replace('/[^\P{C}\s]+/u', '', $source));

        return mb_substr($source, 0, self::LENGTH);
    }

    private static function htmlToText(string $html): string
    {
        $html = (string) preg_replace('#<(script|style|head)\b[^>]*>.*?</\1\s*>#is', ' ', $html);
        $html = (string) preg_replace('#<br\s*/?>|</(p|div|tr|li|h[1-6])>#i', ' ', $html);

        return strip_tags($html);
    }
}
