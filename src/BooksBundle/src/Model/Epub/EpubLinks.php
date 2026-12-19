<?php

namespace App\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EpubReadException;

/**
 * The references from one file of a book to the others (README §6.10), found in its bytes as they are, so that a
 * rename can change them one by one and leave every other byte of the file as it was: an XHTML page with "&nbsp;"
 * does not load in DOM, and DOM would rewrite the whole file anyway.
 *
 * - XML files (XHTML, the package document, the NCX, SVG, SMIL): the values of the attributes href, src,
 *   xlink:href (any "prefix:href"), poster, data and srcset (each URL of it) of the start tags, outside comments,
 *   CDATA sections and the content of <script>; the href of <?xml-stylesheet?>; the url() and @import of <style>
 *   elements and style attributes.
 * - CSS files: url() and @import "…", outside comments and strings, with their CSS escapes ("\)") read. Not the
 *   strings of image-set().
 * - META-INF/encryption.xml: the URI of each CipherReference, relative to the root of the book.
 *
 * Each reference has the byte range of its value in the file, the href as the book means it (XML character
 * references decoded), the path it resolves to (EpubPackage::resolveHref(); a link inside the same file, to a
 * site or to data: is not a reference) and what follows the path ("#fragment", "?query"), kept as written.
 * encode() gives the bytes of a new href for that place: XML-escaped in an attribute (& < and its quote),
 * percent-encoded where CSS would end the URL (quotes, parentheses, spaces).
 *
 * The scan is made with patterns, not a parser: it reads a well-formed file right, and the rename refuses files
 * that are not (the well-formedness check of README §6.9); the list of the references left by a delete is only
 * shown.
 */
final class EpubLinks
{
    public const string KIND_XML = 'xml';
    public const string KIND_CSS = 'css';
    public const string KIND_ENCRYPTION = 'encryption';

    /** Where a reference is written, for encode() */
    private const string IN_ATTRIBUTE = 'attribute';
    private const string IN_CSS = 'css';
    private const string IN_STYLE_ELEMENT = 'style_element';
    private const string IN_STYLE_ATTRIBUTE = 'style_attribute';

    /** Comments, CDATA sections, processing instructions, the DOCTYPE (with its internal subset), start tags */
    private const string MARKUP = '~<!--.*?-->|<!\[CDATA\[.*?\]\]>|<\?.*?\?>|<![A-Za-z][^>\[]*(?:\[.*?\][^>]*)?>|<([A-Za-z_][\w:.\-]*)((?:\s+[^\s=/>]+\s*=\s*(?:"[^"]*"|\'[^\']*\'))*)\s*(/?)>~s';

    private const string ATTRIBUTE = '~\s+([^\s=/>]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~';

    /**
     * url() with its value quoted ("", '', or &quot; / &apos; inside an attribute) or not, @import with a quoted
     * string; CSS escapes ("\)", "\ ", "\26 ") inside them. Strings first, then comments, so that what they hold is
     * skipped: a "/*" in a string starts no comment. A string ends at a line break, as in CSS, so a stray quote does
     * not hide the rest of the file. The repeats are possessive: a group repeated once per character exhausts
     * PCRE's stack on a long value (a font as a data: URL), and nothing is lost, since a backslash starts each
     * escape and nothing else.
     */
    private const string CSS = '~"(?:[^"\\\\\r\n\f]++|\\\\.)*+"|\'(?:[^\'\\\\\r\n\f]++|\\\\.)*+\'|/\*.*?\*/'
        . '|url\(\s*(?:"((?:[^"\\\\]++|\\\\.)*+)"|\'((?:[^\'\\\\]++|\\\\.)*+)\'|&quot;(.*?)&quot;|&apos;(.*?)&apos;|&#34;(.*?)&#34;|&#39;(.*?)&#39;'
        . '|((?:[^\s\'"()\\\\]++|\\\\(?:[0-9a-f]{1,6}(?:\r\n|\s)?|[^0-9a-f\r\n\f]))*+))\s*\)'
        . '|@import\s+(?:"((?:[^"\\\\]++|\\\\.)*+)"|\'((?:[^\'\\\\]++|\\\\.)*+)\')~is';

    /** The CSS quote of each group of the CSS pattern */
    private const array CSS_QUOTES = [1 => '"', 2 => "'", 3 => '&quot;', 4 => '&apos;', 5 => '&#34;', 6 => '&#39;', 7 => '', 8 => '"', 9 => "'"];

    /**
     * The kind of a file, for find(); null when it cannot refer to other files (an image, a font, a script...).
     */
    public static function kindOf(string $name, string $mediaType, bool $xml): ?string
    {
        if ($name === EpubEncryption::PATH) {
            return self::KIND_ENCRYPTION;
        }
        if ($mediaType === 'text/css' || strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'css') {
            return self::KIND_CSS;
        }

        return $xml ? self::KIND_XML : null;
    }

    /**
     * The references of a file to files of the book, in the order of the file.
     *
     * @param string $bytes the file as it is (byte order mark, line breaks)
     * @param string $name  its entry name: its folder is where relative hrefs start (the root for encryption.xml)
     * @param string $kind  KIND_*
     *
     * @return list<array{offset: int, length: int, href: string, path: string, suffix: string, line: int, in: string, quote: string, attribute_quote: string}>
     *
     * @throws EpubReadException when the patterns fail on the file (PCRE's limits): its references are unknown
     */
    public static function find(string $bytes, string $name, string $kind): array
    {
        $baseDir = $kind === self::KIND_ENCRYPTION ? '' : EpubPackage::dirname($name);
        $references = match ($kind) {
            self::KIND_CSS => self::cssReferences($bytes, 0, strlen($bytes), self::IN_CSS, ''),
            default => self::xmlReferences($bytes, $kind),
        };
        $found = [];
        foreach ($references as $reference) {
            [$reference['path'], $reference['suffix']] = self::target($baseDir, $reference['href']);
            // A link inside the same file ("#note"), to a site or to data: names no file of the book
            if ($reference['path'] !== '') {
                $reference['line'] = substr_count($bytes, "\n", 0, $reference['offset']) + 1;
                $found[] = $reference;
            }
        }

        return $found;
    }

    /**
     * The links of an XML file to a place in itself ("#note"), which find() leaves out: a split moves the elements
     * they name into another file (BookSplitMerge). Only the attributes (href, src, xlink:href...), not the url() of
     * CSS, which names SVG paint servers and filters that must stay in their document. Each one has the shape of
     * find()'s references, with an empty path and the whole href ("#note") as its suffix.
     *
     * @return list<array{offset: int, length: int, href: string, path: string, suffix: string, line: int, in: string, quote: string, attribute_quote: string}>
     *
     * @throws EpubReadException when the patterns fail on the file (PCRE's limits)
     */
    public static function findSameDocument(string $bytes): array
    {
        $found = [];
        foreach (self::xmlReferences($bytes, self::KIND_XML) as $reference) {
            $href = trim($reference['href']);
            if ($reference['in'] === self::IN_ATTRIBUTE && str_starts_with($href, '#') && strlen($href) > 1) {
                $found[] = $reference + ['path' => '', 'suffix' => $href, 'line' => substr_count($bytes, "\n", 0, $reference['offset']) + 1];
            }
        }

        return $found;
    }

    /**
     * The bytes to put in place of a reference for a new href (its path relative to the file, already URL-encoded,
     * with its "#fragment").
     *
     * @param array{in: string, quote: string, attribute_quote: string} $reference
     */
    public static function encode(array $reference, string $href): string
    {
        if ($reference['in'] === self::IN_ATTRIBUTE) {
            return self::escapeAttribute($href, $reference['quote']);
        }
        // In CSS, a quote ends a quoted URL, and a quote, a parenthesis or a space ends one that is not quoted:
        // percent-encoded, they mean the same file
        $escapes = match ($reference['quote']) {
            '' => ['"' => '%22', "'" => '%27', '(' => '%28', ')' => '%29', ' ' => '%20', "\t" => '%09', "\n" => '%0A'],
            "'", '&apos;', '&#39;' => ["'" => '%27'],
            default => ['"' => '%22'],
        };
        // Inside XML (a <style> element, maybe in a CDATA section), & and < are encoded too: valid in a URL either way
        if ($reference['in'] === self::IN_STYLE_ELEMENT) {
            $escapes += ['&' => '%26', '<' => '%3C', '>' => '%3E'];
        }
        $href = strtr($href, $escapes);

        return $reference['in'] === self::IN_STYLE_ATTRIBUTE ? self::escapeAttribute($href, $reference['attribute_quote']) : $href;
    }

    /**
     * The path an href resolves to from a folder, and what follows it ("#fragment", "?query"); an empty path for
     * an href to the same file ("#note"), to a site or to data: (nothing of the book).
     *
     * @return array{string, string}
     */
    public static function target(string $baseDir, string $href): array
    {
        $href = trim($href);
        if ($href === '' || str_starts_with($href, '#') || str_starts_with($href, '?') || str_starts_with($href, '//') || preg_match('/^[a-z][a-z0-9+.\-]*:/i', $href)) {
            return ['', ''];
        }
        $cut = strcspn($href, '#?');

        return [EpubPackage::resolveHref($baseDir, substr($href, 0, $cut)), substr($href, $cut)];
    }

    /**
     * @return list<array{offset: int, length: int, href: string, in: string, quote: string, attribute_quote: string}>
     */
    private static function xmlReferences(string $bytes, string $kind): array
    {
        if (!self::matchAll(self::MARKUP, $bytes, $matches)) {
            return [];
        }
        $references = [];
        $skipUntil = 0;
        foreach ($matches as $match) {
            $start = $match[0][1];
            $tagName = $match[1][0] ?? null;
            if ($start < $skipUntil) {
                continue;
            }
            if ($tagName === null) {
                // An xml-stylesheet processing instruction names a style sheet in its href pseudo-attribute,
                // written as an attribute is (quotes, character references)
                if ($kind === self::KIND_XML && preg_match('~^<\?xml-stylesheet(\s.*)\?>$~s', $match[0][0], $instruction, PREG_OFFSET_CAPTURE) && self::matchAll(self::ATTRIBUTE, $instruction[1][0], $found)) {
                    foreach ($found as $attribute) {
                        if ($attribute[1][0] === 'href') {
                            $quote = $attribute[2][0] !== null ? '"' : "'";
                            [$value, $valueOffset] = $attribute[2][0] !== null ? $attribute[2] : $attribute[3];
                            array_push($references, ...self::attributeReferences($kind, 'href', $value, $start + $instruction[1][1] + $valueOffset, $quote));
                        }
                    }
                }
                continue;
            }
            $end = $start + strlen($match[0][0]);
            $attributes = $match[2][0] ?? '';
            if ($attributes !== '' && self::matchAll(self::ATTRIBUTE, $attributes, $found)) {
                foreach ($found as $attribute) {
                    $quote = $attribute[2][0] !== null ? '"' : "'";
                    [$value, $valueOffset] = $attribute[2][0] !== null ? $attribute[2] : $attribute[3];
                    array_push($references, ...self::attributeReferences($kind, $attribute[1][0], $value, $match[2][1] + $valueOffset, $quote));
                }
            }
            // The content of <style> is CSS, the one of <script> is not markup: neither has tags to read
            $local = strtolower(substr($tagName, (int) strrpos(':' . $tagName, ':')));
            if ($kind === self::KIND_XML && ($local === 'style' || $local === 'script') && ($match[3][0] ?? '') === '') {
                $close = preg_match('~</(?:[\w.\-]+:)?' . $local . '\s*>~i', $bytes, $closing, PREG_OFFSET_CAPTURE, $end) ? $closing[0][1] : strlen($bytes);
                if ($local === 'style') {
                    array_push($references, ...self::cssReferences($bytes, $end, $close - $end, self::IN_STYLE_ELEMENT, ''));
                }
                $skipUntil = $close;
            }
        }

        return $references;
    }

    /**
     * @return list<array{offset: int, length: int, href: string, in: string, quote: string, attribute_quote: string}>
     */
    private static function attributeReferences(string $kind, string $attribute, string $value, int $offset, string $quote): array
    {
        $decode = static fn (string $raw): string => html_entity_decode($raw, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $reference = static fn (int $start, string $raw): array => [
            'offset' => $start, 'length' => strlen($raw), 'href' => $decode($raw), 'in' => self::IN_ATTRIBUTE, 'quote' => $quote, 'attribute_quote' => $quote,
        ];
        if ($kind === self::KIND_ENCRYPTION) {
            return $attribute === 'URI' ? [$reference($offset, $value)] : [];
        }
        $name = strtolower($attribute);
        if (in_array($name, ['href', 'src', 'poster', 'data'], true) || str_ends_with($name, ':href')) {
            return [$reference($offset, $value)];
        }
        if ($name === 'srcset') {
            $references = [];
            foreach (self::srcsetUrls($value) as [$start, $raw]) {
                $references[] = $reference($offset + $start, $raw);
            }

            return $references;
        }
        if ($name === 'style') {
            return self::cssReferences($value, 0, strlen($value), self::IN_STYLE_ATTRIBUTE, $quote, $offset);
        }

        return [];
    }

    /**
     * The URLs of a srcset ("a.png 1x, b.png 2x"), as the HTML specification splits it: each candidate is a URL (no
     * white space; commas at its end are not part of it), then its descriptors up to the next comma.
     *
     * @return list<array{int, string}> offset in the value and the URL
     */
    private static function srcsetUrls(string $value): array
    {
        $urls = [];
        $position = 0;
        $length = strlen($value);
        while ($position < $length) {
            $position += strspn($value, " \t\n\r\f,", $position);
            if ($position >= $length) {
                break;
            }
            $url = substr($value, $position, strcspn($value, " \t\n\r\f", $position));
            $trimmed = rtrim($url, ',');
            if ($trimmed !== '') {
                $urls[] = [$position, $trimmed];
            }
            $position += strlen($url);
            // A URL that ended with a comma ended its candidate; otherwise its descriptors run up to the next comma
            if ($trimmed === $url) {
                $comma = strpos($value, ',', $position);
                $position = $comma === false ? $length : $comma + 1;
            }
        }

        return $urls;
    }

    /**
     * The url() and @import of a stretch of CSS.
     *
     * @param int $base where $css starts in the file, when it is an attribute's value
     *
     * @return list<array{offset: int, length: int, href: string, in: string, quote: string, attribute_quote: string}>
     */
    private static function cssReferences(string $css, int $offset, int $length, string $in, string $attributeQuote, int $base = 0): array
    {
        $stretch = substr($css, $offset, $length);
        if (!self::matchAll(self::CSS, $stretch, $matches)) {
            return [];
        }
        $references = [];
        foreach ($matches as $match) {
            foreach (self::CSS_QUOTES as $group => $quote) {
                if (($match[$group][0] ?? null) === null) {
                    continue;
                }
                [$raw, $start] = $match[$group];
                // url() without a value, or an empty one, refers to nothing
                if (trim($raw) !== '') {
                    $references[] = [
                        'offset' => $base + $offset + $start,
                        'length' => strlen($raw),
                        // In XML the value may have character references (&amp;), not in a CSS file; then the CSS
                        // escapes, which the offset and length keep as written
                        'href' => self::cssUnescape($in === self::IN_CSS ? $raw : html_entity_decode($raw, ENT_QUOTES | ENT_XML1, 'UTF-8')),
                        'in' => $in,
                        'quote' => $quote,
                        'attribute_quote' => $attributeQuote,
                    ];
                }
                break;
            }
        }

        return $references;
    }

    /**
     * A CSS URL or string without its escapes: "\)" and "\ " are the character, "\26 " the code point (U+FFFD for 0,
     * a surrogate or beyond U+10FFFF, as CSS reads them), a backslash before a line break continues a string.
     */
    private static function cssUnescape(string $value): string
    {
        if (!str_contains($value, '\\')) {
            return $value;
        }

        return preg_replace_callback('~\\\\(?:([0-9a-f]{1,6})(?:\r\n|[ \t\r\n\f])?|(\r\n|[\r\n\f])|(.))~is', static function (array $match): string {
            if ($match[1] !== null) {
                $code = (int) hexdec($match[1]);

                return $code === 0 || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF) ? "\u{FFFD}" : (string) mb_chr($code, 'UTF-8');
            }

            return $match[2] !== null ? '' : (string) $match[3];
        }, $value, flags: PREG_UNMATCHED_AS_NULL) ?? $value;
    }

    /**
     * preg_match_all() with every match's groups and offsets. A failure (backtracking or recursion limit on a huge or
     * odd file) is not "no reference": the references of the file are unknown.
     *
     * @param-out array<int, array<int, array{?string, int}>> $matches
     */
    private static function matchAll(string $pattern, string $subject, ?array &$matches): int
    {
        $count = preg_match_all($pattern, $subject, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        if ($count === false) {
            throw new EpubReadException(sprintf('Its links cannot be read (%s).', preg_last_error_msg()));
        }

        return $count;
    }

    private static function escapeAttribute(string $value, string $quote): string
    {
        return strtr($value, ['&' => '&amp;', '<' => '&lt;', $quote === "'" ? "'" : '"' => $quote === "'" ? '&apos;' : '&quot;']);
    }
}
