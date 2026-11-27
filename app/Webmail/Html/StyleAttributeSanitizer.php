<?php

namespace App\Webmail\Html;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * symfony/html-sanitizer does not look inside style attributes, so this keeps
 * only presentational declarations from an allowlist and refuses any value
 * that can load resources (url(), image-set, @import), run code
 * (expression, behavior, -moz-binding) or smuggle characters (escapes,
 * comments, markup). Positioning properties are not allowed at all, so a
 * message cannot cover the surrounding UI.
 */
class StyleAttributeSanitizer implements AttributeSanitizerInterface
{
    private const MAX_LENGTH = 2000;

    private const PROPERTIES = [
        'color', 'background', 'background-color',
        'font', 'font-family', 'font-size', 'font-style', 'font-weight', 'font-variant',
        'line-height', 'letter-spacing', 'word-spacing', 'text-align', 'text-decoration',
        'text-indent', 'text-transform', 'white-space', 'word-break', 'word-wrap', 'overflow-wrap',
        'vertical-align', 'direction', 'display', 'float', 'clear',
        'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height',
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'border', 'border-top', 'border-right', 'border-bottom', 'border-left',
        'border-color', 'border-style', 'border-width', 'border-radius',
        'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color',
        'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style',
        'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
        'border-collapse', 'border-spacing', 'table-layout', 'list-style-type', 'list-style-position',
    ];

    private const FORBIDDEN_IN_VALUE = '/url\s*\(|image-set|expression|javascript|vbscript|behaviou?r|binding|@|\\\\|\/\*|[<>{}]|var\s*\(|attr\s*\(|env\s*\(|-moz-|-webkit-/i';

    public function getSupportedElements(): ?array
    {
        return null;
    }

    public function getSupportedAttributes(): ?array
    {
        return ['style'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        if (strlen($value) > self::MAX_LENGTH) {
            return null;
        }

        $kept = [];

        foreach (explode(';', $value) as $declaration) {
            [$property, $propertyValue] = array_pad(explode(':', $declaration, 2), 2, '');
            $property = strtolower(trim($property));
            $propertyValue = trim(str_ireplace('!important', '', $propertyValue));

            if ($propertyValue === '' || ! in_array($property, self::PROPERTIES, true)) {
                continue;
            }

            if (preg_match(self::FORBIDDEN_IN_VALUE, $propertyValue)) {
                continue;
            }

            $kept[] = "{$property}: {$propertyValue}";
        }

        return $kept === [] ? null : implode('; ', $kept);
    }
}
