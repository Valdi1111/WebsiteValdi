<?php

namespace App\BooksBundle\Service\Editor;

use App\BooksBundle\Model\Epub\EpubPackage;

/**
 * Whether the text of an XML-based file of a book (XHTML, the package document, the NCX, SVG, SMIL, any .xml) is
 * well-formed, with each problem at its line and column as the editor shows them (BooksBundle README §6.9).
 *
 * - The text is EpubText's (no byte order mark, "\n" line breaks), parsed as UTF-8 whatever its XML declaration
 *   says: the editor reads and writes every text file as UTF-8, so the lines and columns are the editor's.
 * - libxml never reads a DTD or an external entity, nor the network (LIBXML_NONET, no LIBXML_DTDLOAD or
 *   LIBXML_NOENT, and an entity loader that loads nothing while the check runs).
 * - Not well-formed: libxml's fatal errors (only the first one: the next ones usually follow from it, and the
 *   browsers show the first one too), and its other errors, mostly namespaces (a prefix without its xmlns:...),
 *   which the readers' XML parsers refuse as well. Its warnings are reported, but leave the file well-formed.
 * - Named entities such as &nbsp;: XML knows only &amp; &lt; &gt; &quot; &apos;. A file whose DOCTYPE has an XHTML
 *   public identifier (EPUB 2's "-//W3C//DTD XHTML 1.1//EN", XHTML 1.0...) may use XHTML's: the browsers know them
 *   for those DOCTYPEs, and XML cannot tell they are undeclared since the DTD is not read (libxml only reports
 *   them). Any other name is an error there. Anywhere else (EPUB 3's <!DOCTYPE html>, its "about:legacy-compat"
 *   one, the NCX's DOCTYPE, no DOCTYPE) every named entity but the five is an error, as in a browser.
 *
 * libxml counts columns in characters (code points) from 1, at the place where it stopped; the editor counts them
 * in UTF-16 units (CodeMirror, JavaScript strings), which differ after a character outside the BMP (an emoji, a
 * rare CJK ideograph): the columns are converted.
 */
class XmlWellFormednessChecker
{
    /** Extensions of the XML-based text files of a book */
    public const array XML_EXTENSIONS = ['xhtml', 'html', 'htm', 'opf', 'ncx', 'svg', 'smil', 'xml'];

    /** Extensions of the XHTML files (an .html file in an EPUB is XHTML too) */
    public const array XHTML_EXTENSIONS = ['xhtml', 'html', 'htm'];

    /** At most this many problems per file */
    private const int MAX_PROBLEMS = 20;

    /**
     * libxml's XML_WAR_UNDECLARED_ENTITY: an entity the file does not declare, in a file with an external DTD (or
     * parameter entities). libxml 2.9 (Ubuntu 24.04) reports it as an error, newer versions (Ubuntu 26.04) as a
     * warning: it is judged here by its code, the same on both (without an external DTD, libxml raises the fatal
     * XML_ERR_UNDECLARED_ENTITY instead)
     */
    private const int UNDECLARED_ENTITY_WITH_DTD = 27;

    /**
     * A DOCTYPE with an XHTML (or XHTML and MathML) public identifier, before the root element: the browsers resolve
     * XHTML's named entities for these, without reading the DTD
     */
    private const string XHTML_DOCTYPE = '~\A(?:\s+|<\?[^<>]*\?>|<!--.*?-->)*<!DOCTYPE\s+[^\s>\[]+\s+PUBLIC\s+(["\'])-//(?:W3C//DTD (?:XHTML|MathML)|WAPFORUM//DTD XHTML)\b~s';

    /** @var array<string, true>|null names of XHTML's named entities ("nbsp"...) */
    private static ?array $xhtmlEntities = null;

    /**
     * Whether an entry of the working copy is an XML-based text file (from its extension or its media type).
     */
    public static function isXmlEntry(string $name, ?EpubPackage $package): bool
    {
        if (!EpubTreeBuilder::isTextEntry($name, $package)) {
            return false;
        }
        if (in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::XML_EXTENSIONS, true)) {
            return true;
        }
        $mediaType = EpubTreeBuilder::mediaTypeOf($name, $package);

        return in_array($mediaType, ['application/xml', 'text/xml', 'text/html'], true) || str_ends_with($mediaType, '+xml');
    }

    /**
     * Whether an entry of the working copy is an XHTML file (the files Mend may repair): not the package document,
     * the NCX, SVG...
     */
    public static function isXhtmlEntry(string $name, ?EpubPackage $package): bool
    {
        if (!EpubTreeBuilder::isTextEntry($name, $package)) {
            return false;
        }
        if (in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::XHTML_EXTENSIONS, true)) {
            return true;
        }

        return in_array(EpubTreeBuilder::mediaTypeOf($name, $package), ['application/xhtml+xml', 'text/html'], true);
    }

    /**
     * Checks a text (EpubText's: no byte order mark, "\n" line breaks).
     *
     * @return array{well_formed: bool, problems: list<array{line: int, column: int, severity: string, message: string}>}
     *   lines and columns from 1, the column in UTF-16 units of the line; severity "error" or "warning"
     */
    public function check(string $text): array
    {
        if (trim($text) === '') {
            return ['well_formed' => false, 'problems' => [
                ['line' => 1, 'column' => 1, 'severity' => 'error', 'message' => 'The file is empty: an XML file needs a root element.'],
            ]];
        }

        $lines = explode("\n", $text);
        $xhtmlDoctype = null;
        $problems = [];
        $wellFormed = true;
        foreach ($this->parse($text) as $error) {
            $message = trim($error->message);
            if ($error->level === LIBXML_ERR_WARNING && $error->code !== self::UNDECLARED_ENTITY_WITH_DTD) {
                $severity = 'warning';
            } else {
                if (preg_match("/^Entity '([^']+)' not defined/", $message, $match) && isset(self::xhtmlEntities()[$match[1]])) {
                    $xhtmlDoctype ??= self::hasXhtmlDoctype($text);
                    // Declared by the external DTD as far as XML can tell, and known to the browsers
                    if ($xhtmlDoctype && $error->code === self::UNDECLARED_ENTITY_WITH_DTD) {
                        continue;
                    }
                    $message = sprintf("Entity '%s' not defined: XML knows only &amp; &lt; &gt; &quot; &apos;, XHTML's named entities need an XHTML DOCTYPE", $match[1]);
                }
                $wellFormed = false;
                $severity = 'error';
            }
            [$line, $column] = self::position($lines, $error->line, $error->column);
            $problems[] = ['line' => $line, 'column' => $column, 'severity' => $severity, 'message' => $message];
            // The errors after the first fatal one follow from it (the browsers show the first one only too)
            if ($error->level === LIBXML_ERR_FATAL || count($problems) >= self::MAX_PROBLEMS) {
                break;
            }
        }

        return ['well_formed' => $wellFormed, 'problems' => $problems];
    }

    /**
     * Whether the text's DOCTYPE has an XHTML (or XHTML and MathML) public identifier: where XHTML's named entities
     * (&nbsp;...) are accepted.
     */
    public static function hasXhtmlDoctype(string $text): bool
    {
        return preg_match(self::XHTML_DOCTYPE, $text) === 1;
    }

    /**
     * Parses the text and gives libxml's errors, leaving libxml's settings as they were. Protected for the tests,
     * which give the errors of another libxml version.
     *
     * @return list<\LibXMLError>
     */
    protected function parse(string $text): array
    {
        $internalErrors = libxml_use_internal_errors(true);
        $entityLoader = libxml_get_external_entity_loader();
        libxml_clear_errors();
        // Nothing is ever loaded from outside the text (a DTD, an external entity), whatever it declares
        libxml_set_external_entity_loader(static fn (): null => null);
        try {
            // UTF-8 whatever the XML declaration says: the bytes were checked to be UTF-8 (EpubText)
            \Dom\XMLDocument::createFromString($text, LIBXML_NONET, 'UTF-8');
        } catch (\DOMException|\ValueError) {
            // Not well-formed: the errors tell where
        } finally {
            $errors = libxml_get_errors();
            libxml_clear_errors();
            libxml_set_external_entity_loader($entityLoader);
            libxml_use_internal_errors($internalErrors);
        }

        return $errors;
    }

    /**
     * libxml's line and column (code points from 1) as the editor counts them: the line within the text, the column
     * in UTF-16 units from 1, at most one past the end of the line.
     *
     * @param list<string> $lines
     *
     * @return array{int, int}
     */
    public static function position(array $lines, int $line, int $column): array
    {
        $line = min(max($line, 1), count($lines));
        $prefix = mb_substr($lines[$line - 1], 0, max($column - 1, 0), 'UTF-8');

        return [$line, intdiv(strlen(mb_convert_encoding($prefix, 'UTF-16LE', 'UTF-8')), 2) + 1];
    }

    /**
     * @return array<string, true>
     */
    private static function xhtmlEntities(): array
    {
        if (self::$xhtmlEntities === null) {
            self::$xhtmlEntities = [];
            foreach (get_html_translation_table(HTML_ENTITIES, ENT_QUOTES | ENT_XHTML, 'UTF-8') as $entity) {
                self::$xhtmlEntities[trim($entity, '&;')] = true;
            }
        }

        return self::$xhtmlEntities;
    }
}
