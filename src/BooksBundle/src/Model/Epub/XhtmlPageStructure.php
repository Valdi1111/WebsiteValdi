<?php

namespace App\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EditorException;

/**
 * What the split and the merge (README §6.18, BookSplitMerge) need to know of an XHTML page, read in its bytes in one
 * pass (XhtmlTokenizer), so that they can cut and join it as text and leave every other byte as it was:
 * - where its <html> and <body> start tags and its </body> end tag are, and those start tags themselves;
 * - its anchors: the ids of its elements, and the names of its <a name="…"> (EPUB 2 books link to them too), each at
 *   the offset of its start tag;
 * - the first element child of the body (the merge gives it an id when it has none);
 * - what its <head> links or holds: style sheets, <style> blocks, scripts (the merge compares them);
 * - the elements that the manifest's properties name (svg, math, script, epub:switch), by offset;
 * - the named entity references of its body (&nbsp;), which only some DOCTYPEs allow (the merge checks them);
 * - for a split at a byte offset: the cut moved out of any markup it falls in (a tag, a comment, a CDATA section, a
 *   processing instruction, a reference) to its start, the elements of the body still open there (outermost first),
 *   and whether the body has content on each side of it.
 */
final class XhtmlPageStructure
{
    /** The elements whose presence the manifest's properties tell (mathml, scripted, svg, switch) */
    private const array MARKED_ELEMENTS = ['svg' => true, 'math' => true, 'script' => true, 'switch' => true];

    /**
     * @param list<array{id: string, offset: int}>                       $anchors
     * @param ?array{offset: int, length: int, name: string, id: ?string} $firstChild
     * @param list<array{rel: string, href: string}>                     $headLinks
     * @param list<string>                                               $headStyles the content of each <style>
     * @param list<string>                                               $headScripts the src of each <script>, else its content
     * @param array<string, list<int>>                                   $marked local name => offsets of its start tags
     * @param array<string, int>                                         $entities the named references of the body's
     *                                                                             content ("nbsp") => offset of the first
     * @param list<array{offset: int, length: int, name: string}>        $open the elements open at the cut, outermost first
     */
    private function __construct(
        public readonly string  $bytes,
        public readonly int     $bodyStart,
        public readonly int     $bodyTagLength,
        public readonly int     $bodyEnd,
        public readonly ?string $htmlTag,
        public readonly ?int    $htmlStart,
        public readonly array   $anchors,
        public readonly ?array  $firstChild,
        public readonly array   $headLinks,
        public readonly array   $headStyles,
        public readonly array   $headScripts,
        public readonly array   $marked,
        public readonly array   $entities,
        public readonly ?int    $cut,
        public readonly bool    $cutInBody,
        public readonly array   $open,
        public readonly bool    $contentBefore,
        public readonly bool    $contentAfter,
    ) {
    }

    /**
     * Reads a page (well-formed: XmlWellFormednessChecker first).
     *
     * @param ?int $cut a byte offset to split at, or null
     *
     * @throws EditorException when its markup cannot be read, or it has no <body>
     */
    public static function read(string $bytes, ?int $cut = null): self
    {
        $open = [];
        $bodyDepth = null;
        $bodyStart = null;
        $bodyTagLength = 0;
        $bodyEnd = null;
        $htmlTag = null;
        $htmlStart = null;
        $headDepth = null;
        $anchors = [];
        $firstChild = null;
        $headLinks = [];
        $headStyles = [];
        $headScripts = [];
        $marked = [];
        $entities = [];
        // The start of the content of the <style> or <script> of the head being read
        $rawStart = null;
        $cutDone = $cut === null;
        $cutInBody = false;
        $openAtCut = [];
        $contentBefore = false;
        $contentAfter = false;
        $previousEnd = 0;

        // Whether the body is open (its content is being read), and where content goes: before or after the cut
        $inBody = static function () use (&$bodyDepth, &$bodyEnd, &$open): bool {
            return $bodyDepth !== null && $bodyEnd === null && count($open) >= $bodyDepth;
        };
        $content = static function (int $start, int $end) use (&$contentBefore, &$contentAfter, &$cut): void {
            if ($cut === null || $start < $cut) {
                $contentBefore = true;
            }
            if ($cut !== null && $end > $cut) {
                $contentAfter = true;
            }
        };

        foreach (XhtmlTokenizer::tokens($bytes) as [$type, $offset, $length, $name]) {
            if (!$cutDone && $offset + $length > $cut) {
                // A cut inside markup moves to its start; the open elements are those before it
                if ($offset < $cut) {
                    $cut = $offset;
                }
                $cutDone = true;
                $cutInBody = $bodyDepth !== null && $bodyEnd === null && $cut >= $bodyStart + $bodyTagLength;
                $openAtCut = $cutInBody ? array_slice($open, $bodyDepth) : [];
            }
            // The text before this token
            if ($inBody() && $offset > $previousEnd) {
                self::textContent($bytes, $previousEnd, $offset, $cut, $content);
            }
            $previousEnd = $offset + $length;

            if ($type === XhtmlTokenizer::START || $type === XhtmlTokenizer::EMPTY) {
                $tag = substr($bytes, $offset, $length);
                $local = XhtmlTokenizer::localName((string) $name);
                foreach (XhtmlTokenizer::attributes($tag) as $attribute) {
                    if ($attribute['name'] === 'id' || ($attribute['name'] === 'name' && $local === 'a')) {
                        $anchors[] = ['id' => $attribute['value'], 'offset' => $offset];
                    }
                }
                if (isset(self::MARKED_ELEMENTS[$local])) {
                    $marked[$local][] = $offset;
                }
                if ($open === [] && $local === 'html') {
                    $htmlTag = $tag;
                    $htmlStart = $offset;
                }
                if ($bodyDepth === null && $local === 'body' && count($open) === 1) {
                    $bodyStart = $offset;
                    $bodyTagLength = $length;
                    $bodyDepth = 2;
                    if ($type === XhtmlTokenizer::EMPTY) {
                        // <body/>: an empty body, with no end tag
                        $bodyEnd = $offset + $length;
                    }
                } elseif ($inBody()) {
                    if ($firstChild === null && count($open) === $bodyDepth) {
                        $firstChild = ['offset' => $offset, 'length' => $length, 'name' => (string) $name, 'id' => XhtmlTokenizer::attribute($tag, 'id')];
                    }
                    // An element after the cut is content of the second part; one before it only once closed (an
                    // element still open at the cut is in both parts, as an empty shell in the first one)
                    if ($cut !== null && $offset >= $cut) {
                        $contentAfter = true;
                    } elseif ($type === XhtmlTokenizer::EMPTY) {
                        $contentBefore = true;
                    }
                }
                if ($headDepth === null && $bodyDepth === null && $local === 'head' && count($open) === 1 && $type === XhtmlTokenizer::START) {
                    $headDepth = 2;
                } elseif ($headDepth !== null && count($open) === $headDepth) {
                    if ($local === 'link') {
                        $headLinks[] = ['rel' => (string) XhtmlTokenizer::attribute($tag, 'rel'), 'href' => (string) XhtmlTokenizer::attribute($tag, 'href')];
                    } elseif ($local === 'script' && XhtmlTokenizer::attribute($tag, 'src') !== null) {
                        $headScripts[] = (string) XhtmlTokenizer::attribute($tag, 'src');
                    } elseif (($local === 'style' || $local === 'script') && $type === XhtmlTokenizer::START) {
                        $rawStart = $offset + $length;
                    }
                }
                if ($type === XhtmlTokenizer::START) {
                    $open[] = ['offset' => $offset, 'length' => $length, 'name' => (string) $name];
                }
            } elseif ($type === XhtmlTokenizer::END) {
                $element = array_pop($open);
                if ($element === null || $element['name'] !== $name) {
                    throw new EditorException(sprintf('The end tag </%s> at line %d closes no element.', $name, substr_count($bytes, "\n", 0, $offset) + 1));
                }
                $local = XhtmlTokenizer::localName((string) $name);
                if ($headDepth !== null && count($open) === $headDepth && $rawStart !== null) {
                    $raw = substr($bytes, $rawStart, $offset - $rawStart);
                    if ($local === 'style') {
                        $headStyles[] = $raw;
                    } elseif (trim($raw) !== '') {
                        $headScripts[] = $raw;
                    }
                    $rawStart = null;
                }
                if ($headDepth !== null && count($open) === $headDepth - 1) {
                    $headDepth = null;
                }
                if ($bodyDepth !== null && $bodyEnd === null && count($open) === $bodyDepth - 1) {
                    $bodyEnd = $offset;
                } elseif ($inBody() && ($cut === null || $offset + $length <= $cut)) {
                    // An element closed before the cut: content of the first part
                    $contentBefore = true;
                }
            } elseif ($inBody() && ($type === XhtmlTokenizer::REFERENCE || ($type === XhtmlTokenizer::CDATA && trim(substr($bytes, $offset + 9, $length - 12)) !== ''))) {
                $content($offset, $offset + $length);
                if ($type === XhtmlTokenizer::REFERENCE && $bytes[$offset + 1] !== '#') {
                    $entities[substr($bytes, $offset + 1, $length - 2)] ??= $offset;
                }
            }
        }
        if ($open !== []) {
            throw new EditorException(sprintf('<%s> is not closed.', $open[array_key_last($open)]['name']));
        }
        if ($bodyStart === null || $bodyEnd === null) {
            throw new EditorException('The page has no <body>.');
        }
        if (!$cutDone) {
            // A cut after the last markup: outside the body
            $cutInBody = false;
        }

        return new self(
            $bytes,
            $bodyStart,
            $bodyTagLength,
            $bodyEnd,
            $htmlTag,
            $htmlStart,
            $anchors,
            $firstChild,
            $headLinks,
            $headStyles,
            $headScripts,
            $marked,
            $entities,
            $cut,
            $cutInBody,
            $openAtCut,
            $contentBefore,
            $contentAfter,
        );
    }

    /**
     * The <body> start tag.
     */
    public function bodyTag(): string
    {
        return substr($this->bytes, $this->bodyStart, $this->bodyTagLength);
    }

    /**
     * Where the content of the body starts: after its start tag.
     */
    public function contentStart(): int
    {
        return $this->bodyStart + $this->bodyTagLength;
    }

    /**
     * Whether the body is an empty-element tag (<body/>): it has no end tag before which content could go.
     */
    public function isBodyEmptyElement(): bool
    {
        return $this->bodyEnd === $this->contentStart() && str_ends_with($this->bodyTag(), '/>');
    }

    /**
     * The id of the <body>, null when it has none.
     */
    public function bodyId(): ?string
    {
        return XhtmlTokenizer::attribute($this->bodyTag(), 'id');
    }

    /**
     * The anchors of the body's content (not of the <body> itself nor of the head), by id: the offset of the first
     * element with that id.
     *
     * @return array<string, int>
     */
    public function contentAnchors(): array
    {
        $anchors = [];
        foreach ($this->anchors as ['id' => $id, 'offset' => $offset]) {
            if ($offset >= $this->contentStart() && $offset < $this->bodyEnd) {
                $anchors[$id] ??= $offset;
            }
        }

        return $anchors;
    }

    /**
     * Whether the page has, between two offsets, an element of a local name the manifest's properties tell (svg,
     * math, script, switch).
     */
    public function hasElement(string $local, int $from = 0, ?int $to = null): bool
    {
        foreach ($this->marked[$local] ?? [] as $offset) {
            if ($offset >= $from && ($to === null || $offset < $to)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The line (from 1) of a byte offset.
     */
    public function lineOf(int $offset): int
    {
        return substr_count($this->bytes, "\n", 0, $offset) + 1;
    }

    /**
     * Text between two tokens of the body: content when it is more than white space, on the side of the cut where it
     * is (both when the cut falls in it).
     *
     * @param callable(int, int): void $content
     */
    private static function textContent(string $bytes, int $start, int $end, ?int $cut, callable $content): void
    {
        if ($cut !== null && $start < $cut && $end > $cut) {
            self::textContent($bytes, $start, $cut, $cut, $content);
            self::textContent($bytes, $cut, $end, $cut, $content);

            return;
        }
        if (strspn($bytes, " \t\r\n", $start, $end - $start) < $end - $start) {
            $content($start, $end);
        }
    }
}
