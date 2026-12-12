<?php

namespace App\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Service\Epub\EpubPackageReader;

/**
 * An XHTML page of the book read for the table of contents (README §6.12): its headings h1–h6 in document order, with
 * their level, text and id, and the ids of the page; ids added to headings by a change of the text alone.
 *
 * - The headings and their text come from DOM, on a copy of the page whose named entities (&nbsp;, &eacute;...) are
 *   written as numbers: without its DTD libxml refuses them, or loads the page and drops them (with an XHTML 1.1
 *   DOCTYPE). That copy is never written.
 * - An id is added by inserting ` id="…"` right after "<hN" in the bytes of the page, so every other byte stays as it
 *   was (DOM would write the whole page again: quotes, entities, empty tags, and pages with &nbsp; do not load).
 * - To find those start tags the bytes are scanned in one pass, comments, CDATA sections, processing instructions and
 *   the DOCTYPE skipped, and the n-th "<hN" is matched with the n-th heading of DOM: the same level and the same id,
 *   else the page is refused rather than changed at the wrong place.
 */
final class EpubXhtmlPage
{
    /** The ids added to headings: an XML name in ASCII ("toc-1", "chapter_2") */
    public const string ID_PATTERN = '/^[A-Za-z_][A-Za-z0-9_.-]*$/';

    /** Most ids anchors() lists: a page with an id on every sentence (Kobo's spans) has thousands */
    public const int MAX_ANCHORS = 5000;

    /** A comment, a CDATA section, a processing instruction, the DOCTYPE, or the start of a heading's start tag */
    private const string TOKENS = '/<!--.*?-->|<!\[CDATA\[.*?\]\]>|<\?.*?\?>|<!DOCTYPE(?:[^\[>]|\[.*?\])*>|<h([1-6])(?=[\s\/>])/s';
    /** A whole start tag from "<hN": its attributes, quoted values may hold ">" */
    private const string START_TAG = '/\G<h[1-6]((?:\s+[^\s=\/>]+\s*=\s*(?:"[^"]*"|\'[^\']*\'))*)\s*\/?>/';
    private const string ATTRIBUTE = '/\s+([^\s=\/>]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/';

    /**
     * @param list<array{level: int, title: string, id: ?string, classes: list<string>, offset: int, line: int}> $headings
     *        offset: of the "<" of the start tag in the bytes; line: from 1
     * @param array<string, true> $ids the ids of the page
     */
    private function __construct(
        public readonly string $name,
        public readonly string $bytes,
        public readonly array  $headings,
        private readonly array $ids,
    ) {
    }

    /**
     * @throws EditorException when the page is not UTF-8, not well-formed, or its headings cannot be matched with its text
     */
    public static function read(string $name, string $bytes): self
    {
        $document = self::parse($name, $bytes);
        $xpath = new \DOMXPath($document);
        // name(): unprefixed elements, as the scan of the text finds them
        $elements = $xpath->query('//*[name()="h1" or name()="h2" or name()="h3" or name()="h4" or name()="h5" or name()="h6"]');
        $tags = self::headingTags($name, $bytes);
        if ($elements->length !== count($tags)) {
            throw new EditorException(sprintf('The headings of "%s" cannot be matched with its text (%d found by the parser, %d in the text).', $name, $elements->length, count($tags)));
        }

        $headings = [];
        foreach ($elements as $index => $element) {
            /** @var \DOMElement $element */
            $tag = $tags[$index];
            $id = $element->hasAttribute('id') ? $element->getAttribute('id') : null;
            if ((int) substr($element->nodeName, 1) !== $tag['level'] || $id !== $tag['id']) {
                throw new EditorException(sprintf('The headings of "%s" cannot be matched with its text (line %d).', $name, $tag['line']));
            }
            $headings[] = [
                'level' => $tag['level'],
                'title' => self::title($xpath, $element),
                'id' => $id,
                'classes' => preg_split('/\s+/', trim($element->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY) ?: [],
                'offset' => $tag['offset'],
                'line' => $tag['line'],
            ];
        }
        $ids = [];
        foreach ($xpath->query('//@id') as $attribute) {
            $ids[$attribute->nodeValue] = true;
        }

        return new self($name, $bytes, $headings, $ids);
    }

    /**
     * The elements of a page that have an id, for the target of an entry of the table of contents: {id, tag, text}
     * (text: the beginning of the element's text). A page that does not parse gives the ids of its start tags,
     * without text. At most MAX_ANCHORS.
     *
     * @return array{anchors: list<array{id: string, tag: string, text: ?string}>, truncated: bool}
     */
    public static function anchors(string $name, string $bytes): array
    {
        $anchors = [];
        try {
            $xpath = new \DOMXPath(self::parse($name, $bytes));
            foreach ($xpath->query('//*[@id]') as $element) {
                /** @var \DOMElement $element */
                $text = mb_substr(EpubXmlNodes::text($element), 0, 80);
                $anchors[] = ['id' => $element->getAttribute('id'), 'tag' => $element->localName, 'text' => $text === '' ? null : $text];
            }
        } catch (EditorException) {
            if (mb_check_encoding($bytes, 'UTF-8')) {
                preg_match_all('/<([A-Za-z][\w:.-]*)(?:\s+[^\s=\/>]+\s*=\s*(?:"[^"]*"|\'[^\']*\'))*?\s+id\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', $bytes, $matches, PREG_SET_ORDER);
                foreach ($matches as $match) {
                    $anchors[] = ['id' => html_entity_decode(($match[3] ?? '') !== '' ? $match[3] : $match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'tag' => $match[1], 'text' => null];
                }
            }
        }

        return ['anchors' => array_slice($anchors, 0, self::MAX_ANCHORS), 'truncated' => count($anchors) > self::MAX_ANCHORS];
    }

    public function hasId(string $id): bool
    {
        return isset($this->ids[$id]);
    }

    /**
     * An id for each heading that has none ("toc-1", "toc-2"...), none of them used in the page.
     *
     * @return array<int, string> heading index => id
     */
    public function proposeIds(): array
    {
        $taken = $this->ids;
        $proposed = [];
        $number = 0;
        foreach ($this->headings as $index => $heading) {
            if ($heading['id'] !== null) {
                continue;
            }
            do {
                $id = 'toc-' . ++$number;
            } while (isset($taken[$id]));
            $taken[$id] = true;
            $proposed[$index] = $id;
        }

        return $proposed;
    }

    /**
     * The bytes of the page with an id added to headings, every other byte as it was. A heading that already has that
     * id is left as it is.
     *
     * @param array<int, string> $ids heading index => id
     *
     * @throws EditorException a heading the page does not have, or that has another id; an id that is not an XML name
     *                         or is already used in the page
     */
    public function withIds(array $ids): string
    {
        $insertions = [];
        $added = [];
        foreach ($ids as $index => $id) {
            $heading = $this->headings[$index] ?? throw new EditorException(sprintf('"%s" has no heading %d.', $this->name, $index + 1));
            if ($heading['id'] !== null) {
                if ($heading['id'] === $id) {
                    continue;
                }
                throw new EditorException(sprintf('The heading "%s" of "%s" already has the id "%s".', $heading['title'], $this->name, $heading['id']));
            }
            if (!preg_match(self::ID_PATTERN, $id)) {
                throw new EditorException(sprintf('"%s" cannot be an id: letters, digits, "_", "-" and "." only, not starting with a digit.', $id));
            }
            if (isset($this->ids[$id]) || isset($added[$id])) {
                throw new EditorException(sprintf('"%s" already has an element with the id "%s".', $this->name, $id));
            }
            $added[$id] = true;
            // Right after "<hN"
            $insertions[$heading['offset'] + 3] = ' id="' . $id . '"';
        }
        // From the end, so the offsets before stay right
        krsort($insertions);
        $bytes = $this->bytes;
        foreach ($insertions as $offset => $text) {
            $bytes = substr_replace($bytes, $text, $offset, 0);
        }

        return $bytes;
    }

    /**
     * @throws EditorException
     */
    private static function parse(string $name, string $bytes): \DOMDocument
    {
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            throw new EditorException(sprintf('"%s" is not UTF-8.', $name));
        }
        $xml = preg_replace_callback('/&([A-Za-z][A-Za-z0-9]*);/', static function (array $match): string {
            if (in_array($match[1], ['amp', 'lt', 'gt', 'quot', 'apos'], true)) {
                return $match[0];
            }
            $decoded = html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $match[0]) {
                // Unknown: the parser says so
                return $match[0];
            }

            return implode('', array_map(static fn (string $character): string => sprintf('&#x%X;', mb_ord($character, 'UTF-8')), mb_str_split($decoded, 1, 'UTF-8')));
        }, $bytes) ?? $bytes;
        try {
            return EpubPackageReader::loadXml($xml, $name);
        } catch (EpubReadException $e) {
            throw new EditorException($e->getMessage(), 0, $e);
        }
    }

    /**
     * The start tags of the headings in the bytes, in document order.
     *
     * @return list<array{level: int, offset: int, line: int, id: ?string}>
     */
    private static function headingTags(string $name, string $bytes): array
    {
        preg_match_all(self::TOKENS, $bytes, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $tags = [];
        foreach ($matches as $match) {
            if (!isset($match[1]) || $match[1][1] < 0) {
                continue;
            }
            $offset = $match[0][1];
            $line = substr_count($bytes, "\n", 0, $offset) + 1;
            if (!preg_match(self::START_TAG, $bytes, $tag, 0, $offset)) {
                throw new EditorException(sprintf('The heading at line %d of "%s" cannot be read.', $line, $name));
            }
            $id = null;
            preg_match_all(self::ATTRIBUTE, $tag[1], $attributes, PREG_SET_ORDER);
            foreach ($attributes as $attribute) {
                if ($attribute[1] === 'id') {
                    $id = html_entity_decode(array_key_exists(3, $attribute) ? $attribute[3] : $attribute[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    break;
                }
            }
            $tags[] = ['level' => (int) $match[1][0], 'offset' => $offset, 'line' => $line, 'id' => $id];
        }

        return $tags;
    }

    /**
     * The text of a heading; for a heading that is only an image, its alt text, else its title attribute.
     */
    private static function title(\DOMXPath $xpath, \DOMElement $heading): string
    {
        $title = EpubXmlNodes::text($heading);
        if ($title !== '') {
            return $title;
        }
        foreach ($xpath->query('.//*[local-name()="img"]/@alt', $heading) as $alt) {
            if (trim($alt->nodeValue) !== '') {
                return trim(preg_replace('/\s+/u', ' ', $alt->nodeValue) ?? '');
            }
        }

        return trim($heading->getAttribute('title'));
    }
}
