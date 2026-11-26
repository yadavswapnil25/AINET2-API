<?php

namespace App\Services\Adda;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * Cuts article HTML down to a safe, simple subset before it is stored or
 * shown on the website: paragraphs, headings, text formatting, lists, quotes,
 * tables, links and images. Scripts, styles, event handlers, iframes and any
 * other tag or attribute not listed here are removed.
 */
class HtmlSanitizer
{
    /** Allowed tags and the attributes each may keep. */
    private const ALLOWED = [
        'p' => [], 'br' => [], 'hr' => [], 'div' => [], 'span' => [],
        'h2' => [], 'h3' => [], 'h4' => [], 'h5' => [], 'h6' => [],
        'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 's' => [],
        'sub' => [], 'sup' => [], 'small' => [], 'mark' => [],
        'blockquote' => [], 'pre' => [], 'code' => [],
        'ul' => [], 'ol' => ['start'], 'li' => [],
        'a' => ['href', 'title'],
        'img' => ['src', 'alt', 'title', 'width', 'height'],
        'figure' => [], 'figcaption' => [],
        'table' => [], 'caption' => [], 'thead' => [], 'tbody' => [], 'tfoot' => [], 'tr' => [],
        'th' => ['colspan', 'rowspan'], 'td' => ['colspan', 'rowspan'],
    ];

    /** Removed together with everything inside them. */
    private const DROP = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input',
        'button', 'select', 'textarea', 'svg', 'math', 'noscript', 'template', 'link', 'meta', 'base',
        'head', 'title', 'video', 'audio', 'canvas',
    ];

    /** Attributes that must be whole numbers. */
    private const NUMERIC = ['width', 'height', 'colspan', 'rowspan', 'start'];

    public function sanitize(?string $html): string
    {
        $html = trim((string) $html);
        if ($html === '') {
            return '';
        }

        // Old posts were sometimes saved as plain text with line breaks.
        if (! preg_match('/<(p|div|br|ul|ol|h[1-6]|blockquote|table|figure|pre)\b/i', $html)) {
            $html = $this->textToParagraphs($html);
        }

        $doc = self::loadFragment($html);
        $root = (new DOMXPath($doc))->query('//div[@id="__adda_root"]')->item(0);
        if (! $root) {
            return '';
        }

        $this->cleanChildren($root);

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        // Empty paragraphs left behind by editors and by the clean-up above.
        $out = preg_replace('#<p>(?:\s|&nbsp;|\xC2\xA0|<br\s*/?>)*</p>#u', '', $out);

        return trim($out);
    }

    /**
     * Text only, with whitespace collapsed (for excerpts and reading time).
     */
    public static function plainText(?string $html): string
    {
        $html = preg_replace('#<(br|/p|/div|/li|/h[1-6]|/blockquote)\b[^>]*>#i', ' ', (string) $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', $text)));
    }

    /**
     * Parse an HTML fragment as UTF-8 inside <div id="__adda_root">.
     */
    public static function loadFragment(string $html): DOMDocument
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML(
            '<?xml encoding="UTF-8"><html><body><div id="__adda_root">' . $html . '</div></body></html>',
            LIBXML_NONET | LIBXML_COMPACT
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $doc;
    }

    private function cleanChildren(DOMNode $node): void
    {
        // Copy the list first: cleaning changes the tree while we walk it.
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                $this->cleanElement($child);
            } elseif (in_array($child->nodeType, [XML_COMMENT_NODE, XML_PI_NODE, XML_CDATA_SECTION_NODE], true)) {
                $node->removeChild($child);
            }
        }
    }

    private function cleanElement(DOMElement $el): void
    {
        $tag = strtolower($el->nodeName);

        if (in_array($tag, self::DROP, true)) {
            $el->parentNode->removeChild($el);

            return;
        }

        // The page title is the h1 on the website, so headings in the text start at h2.
        if ($tag === 'h1') {
            $el = $this->rename($el, 'h2');
            $tag = 'h2';
        }

        if (! array_key_exists($tag, self::ALLOWED)) {
            $this->cleanChildren($el);
            $this->unwrap($el);

            return;
        }

        foreach (iterator_to_array($el->attributes) as $attr) {
            $name = strtolower($attr->nodeName);
            if (! in_array($name, self::ALLOWED[$tag], true)
                || (in_array($name, self::NUMERIC, true) && ! ctype_digit(trim($attr->nodeValue)))) {
                $el->removeAttribute($attr->nodeName);
            }
        }

        if ($tag === 'a') {
            $href = $this->safeUrl($el->getAttribute('href'), true);
            if ($href === null) {
                // A link to nowhere (or to javascript:) keeps its text only.
                $this->cleanChildren($el);
                $this->unwrap($el);

                return;
            }
            $el->setAttribute('href', $href);
            if (preg_match('#^https?://#i', $href)) {
                $el->setAttribute('target', '_blank');
                $el->setAttribute('rel', 'noopener noreferrer');
            }
        }

        if ($tag === 'img') {
            $src = $this->safeUrl($el->getAttribute('src'), false);
            if ($src === null) {
                $el->parentNode->removeChild($el);

                return;
            }
            $el->setAttribute('src', $src);
            $el->setAttribute('loading', 'lazy');
            if (! $el->hasAttribute('alt')) {
                $el->setAttribute('alt', '');
            }
        }

        $this->cleanChildren($el);

        // A link with nothing left to click on (unwrapped, so a <br> inside survives).
        if ($tag === 'a' && trim($el->textContent) === '' && $el->getElementsByTagName('img')->length === 0) {
            $this->unwrap($el);
        }
    }

    /**
     * http(s) and root-relative URLs (plus mailto/tel/#anchors for links); anything else is refused.
     */
    private function safeUrl(string $url, bool $isLink): ?string
    {
        $url = preg_replace('/[\x00-\x1F\x7F]/', '', trim(str_replace(' ', '%20', $url)));
        if ($url === '') {
            return null;
        }
        if (str_starts_with($url, '//')) {
            return 'https:' . $url;
        }
        if (str_starts_with($url, '/')) {
            return $url;
        }
        if ($isLink && str_starts_with($url, '#')) {
            return $url;
        }
        if (! preg_match('/^([a-z][a-z0-9+.\-]*):/i', $url, $m)) {
            return null;
        }

        $allowed = $isLink ? ['http', 'https', 'mailto', 'tel'] : ['http', 'https'];

        return in_array(strtolower($m[1]), $allowed, true) ? $url : null;
    }

    private function unwrap(DOMElement $el): void
    {
        $parent = $el->parentNode;
        while ($el->firstChild) {
            $parent->insertBefore($el->firstChild, $el);
        }
        $parent->removeChild($el);
    }

    private function rename(DOMElement $el, string $tag): DOMElement
    {
        $new = $el->ownerDocument->createElement($tag);
        while ($el->firstChild) {
            $new->appendChild($el->firstChild);
        }
        $el->parentNode->replaceChild($new, $el);

        return $new;
    }

    private function textToParagraphs(string $text): string
    {
        $paragraphs = preg_split('/\R\s*\R/u', str_replace("\r\n", "\n", $text));

        return implode('', array_map(
            fn ($p) => trim($p) === '' ? '' : '<p>' . nl2br(trim($p), false) . '</p>',
            $paragraphs
        ));
    }
}
