<?php

namespace App\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EpubReadException;

/**
 * The start tags of a page of the book (an XHTML file, an SVG image) read in its bytes for the reports of the editor
 * (README §6.16): the ids it has (the targets of "#fragment" links), the classes of its class attributes, its links to
 * itself ("#note", which EpubLinks leaves out: they name no other file) and the content of its <style> elements, each
 * at its byte offset in the file.
 *
 * Found with patterns, as EpubLinks finds the references (README §6.10): the start tags outside comments, CDATA
 * sections, processing instructions, the DOCTYPE and the content of <script> and <style>, their attributes quoted.
 * That reads a well-formed page right; in a page that is not, a broken tag (<p class=x>) is not seen, so the reports
 * check every page first and count what a page that is not well-formed gives as unsure.
 *
 * - ids: the id and xml:id attributes, and the name of an <a> (an anchor of old books, which browsers and reading
 *   systems follow too);
 * - classes: the words of each class attribute, split at ASCII white space as browsers split it, each with its own
 *   offset; attribute values are read with their character references decoded;
 * - inline scripts: how many <script> elements have code in them (a script may set classes or load files by names no
 *   pattern sees).
 */
final readonly class EpubPageMarkup
{
    /** Comments, CDATA sections, processing instructions, the DOCTYPE (with its internal subset), start tags */
    private const string MARKUP = '~<!--.*?-->|<!\[CDATA\[.*?\]\]>|<\?.*?\?>|<![A-Za-z][^>\[]*(?:\[.*?\][^>]*)?>|<([A-Za-z_][\w:.\-]*)((?:\s+[^\s=/>]+\s*=\s*(?:"[^"]*"|\'[^\']*\'))*)\s*(/?)>~s';

    private const string ATTRIBUTE = '~\s+([^\s=/>]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~';

    /**
     * @param array<string, true>                    $ids       the ids of the page
     * @param list<array{name: string, offset: int}> $classes   every word of every class attribute, in the order of the page
     * @param list<array{href: string, offset: int}> $selfLinks the href and *:href values that start with "#" (offset of the value)
     * @param list<array{int, int}>                  $styles    the byte range [start, end) of the content of each <style>
     * @param int                                    $inlineScripts how many <script> elements have something else than white space in them
     */
    private function __construct(
        public array $ids,
        public array $classes,
        public array $selfLinks,
        public array $styles,
        public int   $inlineScripts = 0,
    ) {
    }

    /**
     * @throws EpubReadException when the patterns fail on the page (PCRE's limits): what it has is unknown
     */
    public static function read(string $bytes): self
    {
        $matches = self::matchAll(self::MARKUP, $bytes);
        $ids = [];
        $classes = [];
        $selfLinks = [];
        $styles = [];
        $inlineScripts = 0;
        $skipUntil = 0;
        foreach ($matches as $match) {
            $start = $match[0][1];
            $tagName = $match[1][0] ?? null;
            if ($tagName === null || $start < $skipUntil) {
                continue;
            }
            $end = $start + strlen($match[0][0]);
            $local = strtolower(substr($tagName, (int) strrpos(':' . $tagName, ':')));
            $attributes = $match[2][0] ?? '';
            if ($attributes !== '') {
                foreach (self::matchAll(self::ATTRIBUTE, $attributes) as $attribute) {
                    $name = $attribute[1][0];
                    [$raw, $valueOffset] = $attribute[2][0] !== null ? $attribute[2] : $attribute[3];
                    $offset = $match[2][1] + $valueOffset;
                    if ($name === 'id' || $name === 'xml:id' || ($name === 'name' && $local === 'a')) {
                        $ids[self::decode($raw)] = true;
                    } elseif ($name === 'class') {
                        array_push($classes, ...self::words($raw, $offset));
                    } elseif ($name === 'href' || str_ends_with($name, ':href')) {
                        $lead = strspn($raw, " \t\n\r");
                        if (($raw[$lead] ?? '') === '#') {
                            $selfLinks[] = ['href' => trim(self::decode($raw)), 'offset' => $offset + $lead];
                        }
                    }
                }
            }
            // The content of <style> is CSS, the one of <script> is not markup: neither has tags to read
            if (($local === 'style' || $local === 'script') && ($match[3][0] ?? '') === '') {
                $close = preg_match('~</(?:[\w.\-]+:)?' . $local . '\s*>~i', $bytes, $closing, PREG_OFFSET_CAPTURE, $end) ? $closing[0][1] : strlen($bytes);
                if ($local === 'style') {
                    $styles[] = [$end, $close];
                } elseif (trim(substr($bytes, $end, $close - $end)) !== '') {
                    ++$inlineScripts;
                }
                $skipUntil = $close;
            }
        }

        return new self($ids, $classes, $selfLinks, $styles, $inlineScripts);
    }

    /**
     * The CSS of a <style> element's content, the same length as its bytes so that its offsets stay those of the
     * file: the markers of a CDATA section ("<![CDATA[", "]]>"), which XML takes away, become spaces.
     */
    public static function styleCss(string $bytes, int $start, int $end): string
    {
        $css = substr($bytes, $start, $end - $start);

        return preg_replace_callback('/<!\[CDATA\[|\]\]>/', static fn (array $marker): string => str_repeat(' ', strlen($marker[0])), $css) ?? $css;
    }

    /**
     * The words of a class attribute, each with the offset of its first byte.
     *
     * @return list<array{name: string, offset: int}>
     */
    private static function words(string $raw, int $offset): array
    {
        $words = [];
        if (preg_match_all('/[^ \t\n\r\f]+/', $raw, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [$word, $wordOffset]) {
                // A character reference may stand for white space ("a&#32;b"): its words share the offset
                foreach (preg_split('/[ \t\n\r\f]+/', self::decode($word), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $name) {
                    $words[] = ['name' => $name, 'offset' => $offset + $wordOffset];
                }
            }
        }

        return $words;
    }

    private static function decode(string $raw): string
    {
        return html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * preg_match_all() with every match's groups and offsets; a failure (PCRE's limits) is not "nothing found".
     *
     * @return list<array<int, array{?string, int}>>
     */
    private static function matchAll(string $pattern, string $subject): array
    {
        if (preg_match_all($pattern, $subject, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) === false) {
            throw new EpubReadException(sprintf('Its markup cannot be read (%s).', preg_last_error_msg()));
        }

        return $matches;
    }
}
