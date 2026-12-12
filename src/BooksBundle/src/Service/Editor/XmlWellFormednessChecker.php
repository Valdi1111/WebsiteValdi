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
 * - Named entities such as &nbsp;: XML knows only &amp; &lt; &gt; &quot; &apos;. In a file whose DOCTYPE names an
 *   external DTD (EPUB 2's XHTML 1.1 and 1.0 DOCTYPEs), an entity the file does not declare itself is declared by
 *   that DTD as far as XML can tell (the DTD is not read): libxml only reports it, and the readers know the XHTML
 *   entities. Those of XHTML are accepted there, any other name is an error. Without such a DOCTYPE (EPUB 3's
 *   <!DOCTYPE html>, no DOCTYPE) every named entity but the five is an error, as for the browsers.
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

    /** libxml's XML_WAR_UNDECLARED_ENTITY: an entity the file does not declare, in a file with an external DTD */
    private const int UNDECLARED_ENTITY_WITH_DTD = 27;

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
        $problems = [];
        $wellFormed = true;
        foreach ($this->parse($text) as $error) {
            $message = trim($error->message);
            if ($error->level === LIBXML_ERR_WARNING) {
                $severity = 'warning';
            } else {
                if ($error->level === LIBXML_ERR_ERROR && $error->code === self::UNDECLARED_ENTITY_WITH_DTD && preg_match("/^Entity '([^']+)' not defined/", $message, $match)) {
                    if (isset(self::xhtmlEntities()[$match[1]])) {
                        continue;
                    }
                    $message = sprintf("Entity '%s' not defined: neither the file nor XHTML declares it", $match[1]);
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
     * Parses the text and gives libxml's errors, leaving libxml's settings as they were.
     *
     * @return list<\LibXMLError>
     */
    private function parse(string $text): array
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
