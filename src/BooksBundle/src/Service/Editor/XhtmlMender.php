<?php

namespace App\BooksBundle\Service\Editor;

/**
 * Mend, like Sigil's: repairs an XHTML file that is not well-formed by reading it as a browser reads HTML (PHP's
 * HTML5 parser, Dom\HTMLDocument, as Sigil uses Gumbo) and writing the tree back as XHTML (BooksBundle README §6.9).
 * It closes what is left open, quotes attributes, escapes a bare "&" or "<", drops a repeated attribute, puts
 * <head> and <body> where they are missing, decodes the named entities XML does not know.
 *
 * The HTML5 parser alone would break a book's XHTML, so around it:
 * - the prolog (XML declaration, DOCTYPE, comments before <html>) is kept as it was when it is well-formed XML,
 *   else rebuilt (a UTF-8 declaration and the DOCTYPE the parser read); a declaration naming another encoding is
 *   set to UTF-8, the encoding the editor writes;
 * - "<a id="x"/>", "<div/>", "<title/>", "<script src="..."/>" are made "<a id="x"></a>" first: HTML ignores the
 *   "/" of an element that is not void, so the rest of the page would end up inside it. Likewise "<br></br>" is made
 *   "<br/>" (HTML reads "</br>" as a second <br>), and the line break right after <pre> or <textarea> is doubled
 *   (HTML drops one);
 * - processing instructions (<?dp n="12"?>), which HTML reads as comments, come back as they were; so do a <tr> and
 *   a <col> written directly in a <table>, which HTML puts in a <tbody> and a <colgroup> (when the file has none);
 * - the "xmlns" attributes of the XHTML elements are dropped, since the serializer declares the namespace itself
 *   (keeping them would write it twice); xmlns:epub is added when epub:type is used without it. Prefixed
 *   attributes (epub:type, xml:lang, xlink:href in SVG) and inline SVG and MathML come out as they went in;
 * - <style> and <script> are raw text for HTML: their source is kept as it was when it is valid XML text
 *   (escapes, a CDATA section), else it is read as XML would and written escaped, with ">" left as it is;
 * - the whitespace HTML moves (between <html> and <head>, after </body>) is put back where it was;
 * - void elements are written "<br/>", a no-break space "&#160;" (it cannot be seen in the editor), every other
 *   entity or character reference as its character; "--" in a comment becomes "- -", control characters go.
 *
 * Then the file's own lines come back wherever the mended line says the same in another form (keepOriginalLines()):
 * the result, and its diff, show the repairs only.
 *
 * Only for files that are not well-formed (a well-formed file is never given here, it stays as it is byte for
 * byte), not for files with prefixed elements or that PCRE cannot prepare (unsupported()), and the result must be
 * checked again: what HTML cannot express (an unknown attribute prefix, an internal DTD subset) is not repaired, and
 * a text Mend cannot read as HTML comes back as it was.
 */
class XhtmlMender
{
    private const string NS_HTML = 'http://www.w3.org/1999/xhtml';
    private const string NS_EPUB = 'http://www.idpf.org/2007/ops';

    /** HTML's void elements: written "<br/>", and their "/>" is left to the parser */
    private const array VOID_ELEMENTS = ['area', 'base', 'basefont', 'bgsound', 'br', 'col', 'embed', 'frame', 'hr', 'img', 'input', 'keygen', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

    /** The attributes of a start tag, as prepare() reads them */
    private const string ATTRIBUTES = '(?:\s+[^\s/>"\'=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))?)*';

    /**
     * The prolog: XML declaration and processing instructions (also without their "?" before ">"), comments, DOCTYPE
     * (with an internal subset), white space
     */
    private const string PROLOG = '/\A(?:\s+|<\?[^<>]*>|<!--.*?-->|<!DOCTYPE\b(?:[^>\[]|\[[^\]]*\])*>)*/is';

    /** Most lines inserted or deleted between the file and its mended text for keepOriginalLines() (LineDiff's memory) */
    private const int MAX_LINE_EDITS = 500;

    /** @var array<string, string>|null XHTML's named entities but the five of XML ("&nbsp;" => U+00A0...) */
    private static ?array $xhtmlCharacters = null;

    public function __construct(private readonly XmlWellFormednessChecker $checker)
    {
    }

    /**
     * Why Mend would damage a text instead of repairing it, or cannot read it; null when it can mend it:
     * - an element with a prefix (<svg:svg>, <m:math>) is an unknown HTML element for the parser: it would come out
     *   in no namespace but its prefix, with its names in lower case (viewbox, lineargradient), still well-formed.
     *   EPUB's own (<epub:switch>) are lower case anyway;
     * - PCRE stops on the text in prepare(), even without JIT.
     */
    public function unsupported(string $text): ?string
    {
        if (preg_match('/<(?!epub:)([A-Za-z][\w.-]*):[A-Za-z][\w.-]*/', $text, $match)) {
            return sprintf('Mend cannot keep elements with a namespace prefix such as <%s>: HTML would lower-case their names.', substr($match[0], 1));
        }
        $prepared = $this->prepare(self::split($text)[1]);

        return is_string($prepared) ? sprintf('Mend cannot read this file: PCRE stopped on it (%s).', $prepared) : null;
    }

    /**
     * The mended text of an XHTML file (EpubText's text: no byte order mark, "\n" line breaks), with the file's own
     * lines wherever they say the same. See unsupported() first.
     */
    public function mend(string $text): string
    {
        $mended = $this->rebuild($text);
        $kept = $this->keepOriginalLines($text, $mended);

        return $kept !== null && $kept !== $mended && $this->checker->check($kept)['well_formed'] ? $kept : $mended;
    }

    /**
     * The mended text with the file's own line in place of every mended line that says the same in another form, so
     * that Mend changes only what it repairs: the serializer writes "<br />" as "<br/>", "&nbsp;" as "&#160;", every
     * character reference as its character, ">" in text as "&gt;", and a Calibre or Sigil page would differ on almost
     * every line.
     *
     * The lines are matched in order (LineDiff) on a key where those forms are one (equivalenceKey()); the lines of
     * the file that match none are dropped, the mended lines that match none are kept. Null when the two differ by
     * more than MAX_LINE_EDITS lines: the mended text is kept as it is. The caller checks the result again.
     */
    private function keepOriginalLines(string $original, string $mended): ?string
    {
        // XHTML's named entities are kept only where the file may use them: under an XHTML DOCTYPE (the mended
        // file's, which is the file's own unless it was broken)
        $namedEntities = XmlWellFormednessChecker::hasXhtmlDoctype($mended);
        $originalLines = explode("\n", $original);
        $mendedLines = explode("\n", $mended);
        $pairs = LineDiff::matches(
            array_map(fn (string $line): string => $this->equivalenceKey($line, $namedEntities), $originalLines),
            array_map(fn (string $line): string => $this->equivalenceKey($line, $namedEntities), $mendedLines),
            self::MAX_LINE_EDITS,
        );
        if ($pairs === null) {
            return null;
        }

        $lines = [];
        $next = 0;
        foreach ($pairs as [$i, $j]) {
            array_push($lines, ...array_slice($mendedLines, $next, $j - $next));
            $lines[] = $originalLines[$i];
            $next = $j + 1;
        }
        array_push($lines, ...array_slice($mendedLines, $next));

        return implode("\n", $lines);
    }

    /**
     * A line with the forms that mean the same made one, each of them well-formed in the file:
     * - " />" and "/>" ending an empty element;
     * - "&gt;" and ">" (but after "]]", where ">" must be escaped);
     * - a character reference and its character, but for the five XML escapes (&#38; is "&amp;", not "&") and the
     *   characters XML forbids;
     * - an XHTML named entity and its character, when the file has an XHTML DOCTYPE ($namedEntities).
     */
    private function equivalenceKey(string $line, bool $namedEntities): string
    {
        $line = preg_replace('~\s+/>~', '/>', $line) ?? $line;
        $line = preg_replace('/(?<!\]\])&gt;/', '>', $line) ?? $line;

        return preg_replace_callback('/&(#[0-9]{1,7}|#[xX][0-9a-fA-F]{1,6}|[A-Za-z][A-Za-z0-9]{1,31});/', static function (array $match) use ($namedEntities): string {
            $reference = $match[1];
            if ($reference[0] !== '#') {
                return $namedEntities ? (self::xhtmlCharacters()[$match[0]] ?? $match[0]) : $match[0];
            }
            $code = $reference[1] === 'x' || $reference[1] === 'X' ? (int) hexdec(substr($reference, 2)) : (int) substr($reference, 1);
            $xmlCharacter = $code === 0x9 || $code === 0xA || $code === 0xD || ($code >= 0x20 && $code <= 0xD7FF)
                || ($code >= 0xE000 && $code <= 0xFFFD) || ($code >= 0x10000 && $code <= 0x10FFFF);

            return $xmlCharacter && !in_array($code, [0x22, 0x26, 0x27, 0x3C, 0x3E], true) ? mb_chr($code, 'UTF-8') : $match[0];
        }, $line) ?? $line;
    }

    /**
     * @return array<string, string>
     */
    private static function xhtmlCharacters(): array
    {
        if (self::$xhtmlCharacters === null) {
            self::$xhtmlCharacters = [];
            foreach (get_html_translation_table(HTML_ENTITIES, ENT_QUOTES | ENT_XHTML, 'UTF-8') as $character => $entity) {
                if (!in_array($character, ['&', '<', '>', '"', "'"], true)) {
                    self::$xhtmlCharacters[$entity] = (string) $character;
                }
            }
        }

        return self::$xhtmlCharacters;
    }

    /**
     * The file read as HTML and written back as XHTML; the text as it was when it cannot be read as HTML (the check
     * that follows refuses it).
     */
    private function rebuild(string $text): string
    {
        [$prolog, $rest] = self::split($text);
        $prepared = $this->prepare($rest);
        if (is_string($prepared)) {
            // PCRE stopped on it (unsupported() says so): parsed unprepared, an "<a/>" could take the rest of the page in
            return $text;
        }
        [$source, $instructions] = $prepared;

        try {
            // The DOCTYPE the parser sees only decides between HTML's quirks and standards modes: always standards
            $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html>' . $source, LIBXML_NOERROR, 'UTF-8');
            $root = $document->documentElement;
            if ($root === null) {
                return $text;
            }

            $this->dropXmlnsAttributes($root);
            $this->declareEpubPrefix($root);
            $this->unwrapImpliedTableElements($root, $rest);
            $protected = $this->protectInstructions($document, $instructions);
            $this->fixComments($document);
            $protected += $this->protectRawText($root);
            $tail = $this->restoreWhitespace($root, $rest);

            $xml = strtr($this->polish($document->saveXml($root)), $protected);
            $after = '';
            for ($node = $root->nextSibling; $node !== null; $node = $node->nextSibling) {
                $after .= strtr($this->polish($document->saveXml($node)), $protected);
            }
        } catch (\Error) {
            // Tens of thousands of nested elements: the serializer runs out of PHP's stack ("Maximum call stack size
            // reached"). libxml would refuse the result anyway: it stops at a depth of 256
            return $text;
        }

        return $this->prolog($prolog) . $xml . $after . $tail;
    }

    /**
     * The prolog of a text (see PROLOG) and the rest.
     *
     * @return array{string, string}
     */
    private static function split(string $text): array
    {
        preg_match(self::PROLOG, $text, $match);
        $prolog = $match[0] ?? '';

        return [$prolog, substr($text, strlen($prolog))];
    }

    /**
     * What XML says and HTML would read otherwise, said the HTML way, outside comments, processing instructions and
     * the content of <script> and <style>:
     * - "<name .../>" of an element that is not void becomes "<name ...></name>";
     * - "<br></br>" (a void element followed by its end tag) becomes "<br/>": HTML reads "</br>" as a second <br>;
     * - a line break right after the start tag of <pre>, <textarea> or <listing> is doubled: HTML drops one;
     * - a CDATA section becomes its text, escaped (HTML reads it as a comment outside SVG and MathML).
     * The processing instructions are noted for protectInstructions().
     *
     * A text that exhausts PCRE's JIT stack (thousands of attributes in one tag) is read again without JIT, which
     * has no such stack. When PCRE stops all the same, the text is not prepared: parsed as it is, an "<a/>" could
     * take the rest of the page in.
     *
     * @return array{string, array<string, true>}|string the source to parse and its processing instructions as
     *   written; or why PCRE stopped
     */
    private function prepare(string $source): array|string
    {
        $pattern = '~<!--.*?-->|(?<instruction><\?[^<>]*>)|(?<cdata><!\[CDATA\[.*?\]\]>)'
            . '|<(?<void>' . implode('|', self::VOID_ELEMENTS) . ')(?<voidAttributes>' . self::ATTRIBUTES . ')\s*></\k<void>\s*>'
            . '|<(?<empty>[A-Za-z][^\s/>]*)(?<attributes>' . self::ATTRIBUTES . ')\s*/>'
            . '|<(?<newline>pre|textarea|listing)' . self::ATTRIBUTES . '\s*>(?=\n)'
            . '|<(?<raw>script|style)\b[^>]*>.*?</\k<raw>\s*>~is';
        $instructions = [];
        $replace = static function (array $match) use (&$instructions): string {
            if (($match['instruction'] ?? null) !== null) {
                $instructions[$match['instruction']] = true;

                return $match[0];
            }
            if (($match['cdata'] ?? null) !== null) {
                return htmlspecialchars(substr($match['cdata'], 9, -3), ENT_NOQUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
            }
            if (($match['void'] ?? null) !== null) {
                return '<' . $match['void'] . $match['voidAttributes'] . '/>';
            }
            $name = $match['empty'] ?? null;
            if ($name !== null && !in_array(strtolower($name), self::VOID_ELEMENTS, true)) {
                return sprintf('<%s%s></%s>', $name, $match['attributes'], $name);
            }
            if (($match['newline'] ?? null) !== null) {
                return $match[0] . "\n";
            }

            return $match[0];
        };

        $prepared = preg_replace_callback($pattern, $replace, $source, flags: PREG_UNMATCHED_AS_NULL);
        if ($prepared === null && preg_last_error() === PREG_JIT_STACKLIMIT_ERROR) {
            $instructions = [];
            $prepared = preg_replace_callback('~(*NO_JIT)' . substr($pattern, 1), $replace, $source, flags: PREG_UNMATCHED_AS_NULL);
        }

        return $prepared === null ? preg_last_error_msg() : [$prepared, $instructions];
    }

    /**
     * HTML puts a <tr> written directly in a <table> into a <tbody> of its own, and a <col> into a <colgroup>, where
     * XHTML takes them as they are: those are taken away again when the text has no <tbody> (<colgroup>) at all.
     * With one, the parser's cannot be told from the file's, and every one is kept.
     */
    private function unwrapImpliedTableElements(\Dom\Element $root, string $source): void
    {
        foreach (['tbody', 'colgroup'] as $name) {
            if (stripos($source, '<' . $name) !== false) {
                continue;
            }
            foreach ($root->querySelectorAll($name) as $element) {
                if ($element->namespaceURI === self::NS_HTML) {
                    $element->replaceWith(...$element->childNodes);
                }
            }
        }
    }

    /**
     * The processing instructions of the text (<?dp n="12"?>), which HTML reads as comments ("?dp n="12"?"): kept
     * as they were, through a placeholder comment the serializer writes as it is. Only those that are XML (a "?"
     * before ">", not the "xml" target); one HTML read as text (in <title>, <textarea>, an attribute value) stays
     * text.
     *
     * @param array<string, true> $instructions the processing instructions of the text, as written
     *
     * @return array<string, string> placeholder comment => processing instruction
     */
    private function protectInstructions(\Dom\HTMLDocument $document, array $instructions): array
    {
        if ($instructions === []) {
            return [];
        }
        $nonce = bin2hex(random_bytes(6));
        $protected = [];
        $wellFormed = [];
        foreach ((new \Dom\XPath($document))->query('//comment()') as $comment) {
            $instruction = '<' . $comment->data . '>';
            if (!isset($instructions[$instruction])) {
                continue;
            }
            $wellFormed[$instruction] ??= $this->checker->check('<x>' . $instruction . '</x>')['well_formed'];
            if ($wellFormed[$instruction]) {
                $placeholder = sprintf('MendInstruction%s%d', $nonce, count($protected));
                $comment->data = $placeholder;
                $protected['<!--' . $placeholder . '-->'] = $instruction;
            }
        }

        return $protected;
    }

    /**
     * Drops the "xmlns" attributes of the XHTML elements: for HTML they are attributes without a namespace, and
     * the serializer would write them next to the declaration it writes itself.
     */
    private function dropXmlnsAttributes(\Dom\Element $root): void
    {
        foreach ([$root, ...$root->querySelectorAll('*')] as $element) {
            if ($element->namespaceURI === self::NS_HTML && ($attribute = $element->getAttributeNodeNS(null, 'xmlns')) !== null) {
                $element->removeAttributeNode($attribute);
            }
        }
    }

    /**
     * Adds xmlns:epub to the root when an epub:... attribute has no declaration of the prefix around it.
     */
    private function declareEpubPrefix(\Dom\Element $root): void
    {
        foreach ([$root, ...$root->querySelectorAll('*')] as $element) {
            foreach ($element->attributes as $attribute) {
                if (!str_starts_with($attribute->name, 'epub:')) {
                    continue;
                }
                for ($scope = $element; $scope !== null; $scope = $scope->parentElement) {
                    if ($scope->hasAttribute('xmlns:epub')) {
                        continue 3;
                    }
                }
                $root->setAttribute('xmlns:epub', self::NS_EPUB);

                return;
            }
        }
    }

    /**
     * XML forbids "--" inside a comment, and a comment ending with "-".
     */
    private function fixComments(\Dom\HTMLDocument $document): void
    {
        foreach ((new \Dom\XPath($document))->query('//comment()') as $comment) {
            $data = $comment->data;
            while (str_contains($data, '--')) {
                $data = str_replace('--', '- -', $data);
            }
            $comment->data = str_ends_with($data, '-') ? $data . ' ' : $data;
        }
    }

    /**
     * The source of <style> and <script> (raw text for HTML): kept as it was when it is valid XML text (its escapes
     * and CDATA sections mean the same once the file is XML again), through a placeholder the serializer cannot
     * escape. Otherwise it is read as XML would (CDATA sections opened, the entities XML knows decoded) and left to
     * the serializer to escape.
     *
     * @return array<string, string> placeholder => source
     */
    private function protectRawText(\Dom\Element $root): array
    {
        $raw = [];
        foreach ($root->querySelectorAll('style, script') as $element) {
            $text = $element->textContent ?? '';
            if ($element->namespaceURI !== self::NS_HTML || $text === '') {
                continue;
            }
            if ($this->checker->check('<x>' . $text . '</x>')['well_formed']) {
                $placeholder = sprintf('MendRawText%s%d', bin2hex(random_bytes(6)), count($raw));
                $raw[$placeholder] = $text;
                $element->textContent = $placeholder;
                continue;
            }
            $parts = preg_split('/(<!\[CDATA\[.*?\]\]>)/s', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
            $decoded = '';
            foreach ($parts as $part) {
                $decoded .= str_starts_with($part, '<![CDATA[')
                    ? substr($part, 9, -3)
                    : html_entity_decode($part, ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
            $element->textContent = $decoded;
        }

        return $raw;
    }

    /**
     * HTML drops the white space between <html> and <head>, and moves the one after </body> (and after </html>)
     * to the end of <body>: both are put back where they were.
     *
     * @return string the white space after </html>, to write after the root
     */
    private function restoreWhitespace(\Dom\Element $root, string $source): string
    {
        $head = $root->firstElementChild;
        if ($head !== null && $head === $root->firstChild && $head->localName === 'head'
            && preg_match('~<html\b[^>]*>(\s+)<head\b~i', $source, $match)) {
            $root->insertBefore($root->ownerDocument->createTextNode($match[1]), $head);
        }

        $body = $root->lastChild;
        if (!$body instanceof \Dom\Element || $body->localName !== 'body'
            || !preg_match('~</body\s*>(\s*)</html\s*>(\s*)\z~i', $source, $match)) {
            return '';
        }
        $moved = $match[1] . $match[2];
        $last = $body->lastChild;
        if ($moved !== '' && $last instanceof \Dom\Text && str_ends_with($last->data, $moved)) {
            $last->data = substr($last->data, 0, -strlen($moved));
            if ($last->data === '') {
                $last->remove();
            }
            if ($match[1] !== '') {
                $root->appendChild($root->ownerDocument->createTextNode($match[1]));
            }

            return $match[2];
        }

        return '';
    }

    /**
     * The serializer's output as a book's XHTML usually is: "<br/>", a no-break space as "&#160;", ">" left as it
     * is in <style> and <script>, no control character. Comments and CDATA sections are left alone.
     */
    private function polish(string $xml): string
    {
        $voids = implode('|', self::VOID_ELEMENTS);
        $pattern = '~(<!--.*?-->|<!\[CDATA\[.*?\]\]>)'
            . '|<(' . $voids . ')(\s[^<>]*?)? />'
            . '|(<(style|script)\b[^<>]*>)([^<]*)(</\5>)'
            . '|\x{A0}~su';
        $xml = preg_replace_callback($pattern, static function (array $match): string {
            if (($match[1] ?? '') !== '') {
                return $match[1];
            }
            if (($match[2] ?? '') !== '') {
                return '<' . $match[2] . ($match[3] ?? '') . '/>';
            }
            if (($match[4] ?? '') !== '') {
                // ">" needs no escape in XML text, except after "]]"
                return $match[4] . preg_replace('/(?<!\]\])&gt;/', '>', $match[6]) . $match[7];
            }

            return '&#160;';
        }, $xml) ?? $xml;

        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $xml) ?? $xml;
    }

    /**
     * The prolog as it was when it is well-formed XML (a UTF-8 encoding in its declaration), else a UTF-8
     * declaration, the DOCTYPE the HTML parser read and the comments.
     */
    private function prolog(string $prolog): string
    {
        $prolog = preg_replace_callback(
            '/\A(\s*<\?xml\b[^>]*?\bencoding\s*=\s*)(["\'])([^"\']*)\2/i',
            static fn (array $match): string => preg_match('/^utf-?8$/i', $match[3]) ? $match[0] : $match[1] . $match[2] . 'utf-8' . $match[2],
            $prolog,
        ) ?? $prolog;
        if ($prolog === '' || $this->checker->check($prolog . '<x/>')['well_formed']) {
            return $prolog;
        }

        $document = \Dom\HTMLDocument::createFromString(preg_replace('/<\?[^<>]*>/', '', $prolog) . '<html></html>', LIBXML_NOERROR, 'UTF-8');
        $rebuilt = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n";
        foreach ($document->childNodes as $node) {
            if ($node instanceof \Dom\DocumentType) {
                $rebuilt .= '<!DOCTYPE ' . $node->name;
                if ($node->publicId !== '') {
                    $rebuilt .= sprintf(' PUBLIC "%s" "%s"', $node->publicId, $node->systemId);
                } elseif ($node->systemId !== '') {
                    $rebuilt .= sprintf(' SYSTEM "%s"', $node->systemId);
                }
                $rebuilt .= ">\n";
            } elseif ($node instanceof \Dom\Comment) {
                $rebuilt .= '<!--' . str_replace('--', '- -', $node->data) . "-->\n";
            }
        }

        return $rebuilt;
    }
}
