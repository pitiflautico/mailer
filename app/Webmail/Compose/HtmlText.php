<?php

namespace App\Webmail\Compose;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/** HTML helpers for composing: plain-text alternative and safe quoting. */
class HtmlText
{
    public static function toText(string $html): string
    {
        $html = preg_replace('#<(script|style|head)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
        $html = preg_replace('#<br\s*/?>#i', "\n", $html) ?? $html;
        $html = preg_replace('#</(p|div|blockquote|li|tr|h[1-6])>#i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    /** Sanitizes third-party HTML before it is embedded in an outgoing message. */
    public static function sanitize(string $html): string
    {
        $sanitizer = new HtmlSanitizer((new HtmlSanitizerConfig)
            ->allowSafeElements()
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowMediaSchemes(['http', 'https', 'data'])
            ->forceHttpsUrls(false));

        return $sanitizer->sanitize($html);
    }

    public static function prefixQuote(string $text): string
    {
        return implode("\n", array_map(fn (string $line) => rtrim('> '.$line), explode("\n", $text)));
    }
}
