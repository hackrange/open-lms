<?php
/**
 * Allowlist HTML sanitizer for instructor-authored rich text.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class HtmlSanitizer
{
    /** Allowed tags mapped to their allowed attributes. */
    private const ALLOWED = [
        'p' => [], 'br' => [], 'hr' => [], 'div' => [], 'span' => [],
        'h1' => [], 'h2' => [], 'h3' => [], 'h4' => [], 'h5' => [], 'h6' => [],
        'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 's' => [],
        'sub' => [], 'sup' => [], 'small' => [], 'mark' => [],
        'ul' => [], 'ol' => ['start'], 'li' => [], 'dl' => [], 'dt' => [], 'dd' => [],
        'blockquote' => [], 'pre' => [], 'code' => [],
        // Collapsible "show answer" sections.
        'details' => ['open'], 'summary' => [],
        'a' => ['href', 'title', 'target', 'rel'],
        'img' => ['src', 'alt', 'title', 'width', 'height'],
        'table' => [], 'thead' => [], 'tbody' => [], 'tfoot' => [],
        'tr' => [], 'td' => ['colspan', 'rowspan'], 'th' => ['colspan', 'rowspan'],
        'caption' => [], 'figure' => [], 'figcaption' => [],
    ];

    /** Elements removed entirely, including their contents. */
    private const STRIP_WITH_CONTENT = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'noscript', 'template', 'svg', 'math'];

    /** Block-level tags, used to detect a <pre> that wraps real content. */
    private const BLOCK = [
        'p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'ul', 'ol', 'li', 'blockquote', 'pre', 'table', 'figure', 'dl', 'hr', 'details',
    ];

    /** CSS properties kept from a style attribute; values are checked in safeCssValue(). */
    private const ALLOWED_CSS = [
        'color', 'background-color', 'text-align',
        'font-weight', 'font-style', 'text-decoration', 'text-decoration-line',
        'font-size',
    ];

    public static function clean(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }

        $dom = new \DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        // Known root element, forced UTF-8.
        $wrapped = '<?xml encoding="UTF-8"><div id="__root__">' . $html . '</div>';
        $dom->loadHTML($wrapped, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();

        $root = $dom->getElementById('__root__');
        if ($root === null) {
            return '';
        }

        self::sanitizeNode($root);

        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $dom->saveHTML($child);
        }
        return trim($out);
    }

    private static function sanitizeNode(\DOMNode $node): void
    {
        // Static copy, so removals don't disturb the traversal.
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof \DOMComment) {
                $child->parentNode?->removeChild($child);
                continue;
            }
            if ($child instanceof \DOMElement) {
                $tag = strtolower($child->tagName);

                if (in_array($tag, self::STRIP_WITH_CONTENT, true)) {
                    $child->parentNode?->removeChild($child);
                    continue;
                }

                if (!isset(self::ALLOWED[$tag])) {
                    // Disallowed tag: unwrap it, keep the sanitized children.
                    self::sanitizeNode($child);
                    self::unwrap($child);
                    continue;
                }

                self::cleanAttributes($child, self::ALLOWED[$tag]);
                self::sanitizeNode($child);

                // A <pre> holding block elements is not a code block; unwrap it.
                if ($tag === 'pre' && self::hasBlockChild($child)) {
                    self::unwrap($child);
                }
            }
            // Text nodes pass through; saveHTML re-encodes them.
        }
    }

    /**
     * @param string[] $allowedAttrs
     */
    private static function cleanAttributes(\DOMElement $el, array $allowedAttrs): void
    {
        foreach (iterator_to_array($el->attributes) as $attr) {
            /** @var \DOMAttr $attr */
            $name = strtolower($attr->name);
            // style is allowed on any element, filtered.
            if ($name === 'style') {
                $clean = self::sanitizeStyle($attr->value);
                if ($clean === '') {
                    $el->removeAttribute($attr->name);
                } else {
                    $el->setAttribute('style', $clean);
                }
                continue;
            }
            if (!in_array($name, $allowedAttrs, true)) {
                $el->removeAttribute($attr->name);
                continue;
            }
            if ($name === 'href' || $name === 'src') {
                if (!self::safeUrl($attr->value, $name === 'src')) {
                    $el->removeAttribute($attr->name);
                }
            }
        }

        if (strtolower($el->tagName) === 'a' && $el->getAttribute('target') === '_blank') {
            $el->setAttribute('rel', 'noopener noreferrer nofollow');
        }
    }

    private static function safeUrl(string $url, bool $allowDataImage): bool
    {
        $url = trim($url);
        if ($url === '') {
            return false;
        }
        // Control characters can smuggle a scheme.
        if (preg_match('/[\x00-\x1F]/', $url)) {
            return false;
        }
        if ($url[0] === '/' || $url[0] === '#' || str_starts_with($url, './') || str_starts_with($url, '../')) {
            return true;
        }
        if ($allowDataImage && preg_match('#^data:image/(png|jpe?g|gif|webp|svg\+xml);base64,#i', $url)) {
            // No SVG data URIs: they can carry script.
            return !preg_match('#^data:image/svg#i', $url);
        }
        return (bool) preg_match('#^(https?:|mailto:)#i', $url);
    }

    private static function sanitizeStyle(string $style): string
    {
        $out = [];
        foreach (explode(';', $style) as $decl) {
            $decl = trim($decl);
            if ($decl === '' || !str_contains($decl, ':')) {
                continue;
            }
            [$prop, $value] = explode(':', $decl, 2);
            $prop = strtolower(trim($prop));
            if (!in_array($prop, self::ALLOWED_CSS, true)) {
                continue;
            }
            $safe = self::safeCssValue($prop, trim($value));
            if ($safe !== null) {
                $out[] = $prop . ': ' . $safe;
            }
        }
        return implode('; ', $out);
    }

    /** Null if the value is unsafe for this property. */
    private static function safeCssValue(string $prop, string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $low = strtolower($value);
        foreach (['url(', 'expression', 'javascript:', 'var(', '/*', '*/', '\\', '<', '>', '@', '&'] as $bad) {
            if (str_contains($low, $bad)) {
                return null;
            }
        }
        if (!preg_match('~^[a-z0-9#%,.\s()/-]+$~i', $value)) {
            return null;
        }
        switch ($prop) {
            case 'text-align':
                return in_array($low, ['left', 'right', 'center', 'justify', 'start', 'end'], true) ? $low : null;
            case 'font-weight':
                return preg_match('/^(normal|bold|bolder|lighter|[1-9]00)$/', $low) ? $low : null;
            case 'font-style':
                return in_array($low, ['normal', 'italic', 'oblique'], true) ? $low : null;
            case 'text-decoration':
            case 'text-decoration-line':
                return preg_match('/^(none|underline|line-through|overline)( (none|underline|line-through|overline))*$/', $low)
                    ? $low : null;
            case 'font-size':
                return preg_match('/^\d{1,3}(\.\d+)?(px|pt|em|rem|%)$/', $low) ? $low : null;
            case 'color':
            case 'background-color':
                return self::safeColor($low) ? $value : null;
        }
        return null;
    }

    private static function safeColor(string $v): bool
    {
        if (preg_match('/^#[0-9a-f]{3,8}$/i', $v)) {
            return true;                       // hex
        }
        if (preg_match('/^[a-z]+$/', $v)) {
            return true;                       // named colour
        }
        return (bool) preg_match('#^(rgb|rgba|hsl|hsla)\(\s*[0-9.,%\s/]+\)$#i', $v);
    }

    private static function hasBlockChild(\DOMElement $el): bool
    {
        foreach ($el->childNodes as $c) {
            if ($c instanceof \DOMElement && in_array(strtolower($c->tagName), self::BLOCK, true)) {
                return true;
            }
        }
        return false;
    }

    private static function unwrap(\DOMElement $el): void
    {
        $parent = $el->parentNode;
        if ($parent === null) {
            return;
        }
        while ($el->firstChild !== null) {
            $parent->insertBefore($el->firstChild, $el);
        }
        $parent->removeChild($el);
    }
}
