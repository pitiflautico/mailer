<?php

namespace App\Webmail\Html;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Turns untrusted email HTML into HTML that is safe to render.
 *
 * Allowlist based: only the elements and attributes below survive, and
 * everything unknown is unwrapped (text kept) or dropped (scripts, frames...).
 * Remote images are removed unless explicitly allowed (tracking pixels);
 * `cid:` images are rewritten to the attachment download URL by the caller's
 * map. The UI must still render the result in a sandboxed iframe.
 */
class HtmlCleaner
{
    /** Elements removed together with everything inside them. */
    private const DROPPED = [
        'script', 'style', 'head', 'title', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet',
        'noscript', 'template', 'svg', 'math', 'form', 'select', 'textarea', 'button', 'input',
        'audio', 'video', 'canvas', 'link', 'meta', 'base', 'xmp', 'plaintext', 'dialog',
    ];

    private const TEXT_ELEMENTS = [
        'p', 'div', 'span', 'br', 'hr', 'b', 'strong', 'i', 'em', 'u', 's', 'strike', 'del', 'ins',
        'sub', 'sup', 'small', 'big', 'blockquote', 'pre', 'code', 'tt', 'kbd', 'samp', 'var', 'mark',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'center', 'abbr',
        'cite', 'q', 'address', 'figure', 'figcaption', 'section', 'article', 'header', 'footer',
        'nav', 'main', 'aside', 'bdi', 'bdo', 'wbr',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption', 'colgroup', 'col',
    ];

    /** Presentational attributes accepted on every allowed element. */
    private const GLOBAL_ATTRIBUTES = [
        'style', 'class', 'dir', 'lang', 'title', 'align', 'valign', 'width', 'height', 'bgcolor',
        'color', 'border', 'cellpadding', 'cellspacing', 'colspan', 'rowspan', 'nowrap', 'span',
        'start', 'type', 'face', 'size',
    ];

    /**
     * @param  array<string, string>  $cidUrls  Content-ID (no <>) => attachment download URL
     */
    public function clean(string $html, bool $allowRemoteImages = false, array $cidUrls = []): CleanedHtml
    {
        $allowed = $this->sanitize($html, true);

        if ($allowRemoteImages) {
            return new CleanedHtml($this->resolveCids($allowed, $cidUrls), false);
        }

        $blocked = $this->sanitize($html, false);

        return new CleanedHtml($this->resolveCids($blocked, $cidUrls), $allowed !== $blocked);
    }

    private function sanitize(string $html, bool $remoteImages): string
    {
        $config = (new HtmlSanitizerConfig)
            ->defaultAction(HtmlSanitizerAction::Block)
            ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])
            ->allowRelativeLinks(false)
            ->allowMediaSchemes($remoteImages ? ['http', 'https', 'cid'] : ['cid'])
            ->allowRelativeMedias(false)
            ->withMaxInputLength(4_000_000)
            ->withAttributeSanitizer(new StyleAttributeSanitizer);

        foreach (self::DROPPED as $element) {
            $config = $config->dropElement($element);
        }

        foreach (self::TEXT_ELEMENTS as $element) {
            $config = $config->allowElement($element, self::GLOBAL_ATTRIBUTES);
        }

        $config = $config
            ->allowElement('a', [...self::GLOBAL_ATTRIBUTES, 'href'])
            ->allowElement('img', [...self::GLOBAL_ATTRIBUTES, 'src', 'alt'])
            ->allowElement('font', self::GLOBAL_ATTRIBUTES)
            ->forceAttribute('a', 'target', '_blank')
            ->forceAttribute('a', 'rel', 'noopener noreferrer');

        return (new HtmlSanitizer($config))->sanitize($this->prepare($html));
    }

    /**
     * Drops non-visible containers up front (their text would otherwise be
     * left behind when the sanitizer unwraps the tags) and rewrites cid: URLs
     * into a form the URL sanitizer accepts (it requires a host).
     */
    private function prepare(string $html): string
    {
        $html = (string) preg_replace('#<(head|title|style|script|noscript|template|xmp|textarea)\b[^>]*>.*?</\1\s*>#is', ' ', $html);

        return (string) preg_replace_callback(
            '/(\bsrc\s*=\s*["\'])\s*cid:([^"\']*)/i',
            fn (array $m) => $m[1].'cid://cid/'.rawurlencode(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5)),
            $html,
        );
    }

    /** @param array<string, string> $cidUrls */
    private function resolveCids(string $html, array $cidUrls): string
    {
        return (string) preg_replace_callback(
            '#\ssrc="cid://cid/([^"]*)"#i',
            function (array $m) use ($cidUrls) {
                $id = trim(rawurldecode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5)), '<>');
                $url = $cidUrls[$id] ?? null;

                return $url === null ? '' : ' src="'.htmlspecialchars($url, ENT_QUOTES).'"';
            },
            $html,
        );
    }
}
