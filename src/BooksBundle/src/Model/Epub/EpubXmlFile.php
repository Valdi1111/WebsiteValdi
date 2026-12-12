<?php

namespace App\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Service\Editor\OriginalLines;
use App\BooksBundle\Service\Editor\XmlWellFormednessChecker;
use App\BooksBundle\Service\Epub\EpubPackageReader;

/**
 * An XML file of the working copy (the package document, the NCX, the nav, an XHTML page...) loaded with DOM to be
 * changed on the server (the file operations, the metadata, the table of contents: README §6.8), then written back
 * through EpubWorkingCopy::write().
 *
 * DOM rewrites a whole file when it writes it: attribute quotes become double, "<a />" becomes "<a/>", character
 * references become characters. So save() writes only when the document really changed (its serialisation differs
 * from the one it had when loaded), the file's own lines come back wherever DOM's say the same in another form
 * (OriginalLines: a Sigil package document keeps its "<item ... />" around a new item), and what DOM cannot keep by
 * itself is put back: the XML declaration as it was (or none), the byte order mark and line breaks of the file
 * (EpubText), the final line break.
 *
 * The bytes are UTF-8 whatever the declaration says (EpubText checked them): the file is read as UTF-8, and a
 * declaration naming another encoding ("ISO-8859-1", "us-ascii") is written with "utf-8", or the file would not
 * read back as what was written.
 */
final class EpubXmlFile
{
    public const string NS_OPF = 'http://www.idpf.org/2007/opf';
    public const string NS_DC = 'http://purl.org/dc/elements/1.1/';
    public const string NS_NCX = 'http://www.daisy.org/z3986/2005/ncx/';
    public const string NS_XHTML = 'http://www.w3.org/1999/xhtml';
    public const string NS_EPUB = 'http://www.idpf.org/2007/ops';
    public const string NS_SVG = 'http://www.w3.org/2000/svg';
    public const string NS_XLINK = 'http://www.w3.org/1999/xlink';

    /** The XPath prefixes registered on $xpath */
    private const array PREFIXES = ['opf' => self::NS_OPF, 'dc' => self::NS_DC, 'ncx' => self::NS_NCX, 'html' => self::NS_XHTML, 'epub' => self::NS_EPUB, 'svg' => self::NS_SVG, 'xlink' => self::NS_XLINK];

    public readonly \DOMXPath $xpath;

    /** The serialisation of the document as it was loaded: what tells whether it changed */
    private readonly string $loaded;

    private function __construct(
        public readonly string       $name,
        public readonly \DOMDocument $document,
        private readonly EpubText    $text,
        private readonly ?string     $declaration,
    ) {
        // Without a declared encoding DOM writes every non-ASCII character as a character reference. Only the
        // serialisation uses it: the declaration written is the file's own, with UTF-8 (serialize())
        $document->encoding = 'UTF-8';
        $this->xpath = new \DOMXPath($document);
        foreach (self::PREFIXES as $prefix => $namespace) {
            $this->xpath->registerNamespace($prefix, $namespace);
        }
        $this->loaded = $this->serialize();
    }

    /**
     * Loads an entry of the working copy (its exact name, as EpubWorkingCopy::resolve() gives it).
     *
     * @throws EditorNotFoundException when the book has no such file
     * @throws EditorException         when the file is not UTF-8 or not well-formed XML (nothing can be changed in
     *                                 it safely: the message says which file and where)
     */
    public static function load(EpubWorkingCopy $copy, string $name): self
    {
        $bytes = $copy->read($name) ?? throw new EditorNotFoundException(sprintf('The book has no file "%s".', $name));
        $text = EpubText::decode($bytes) ?? throw new EditorException(sprintf('"%s" is not UTF-8: it cannot be changed here.', $name));
        $utf8 = self::withUtf8Declaration($text->text);
        try {
            $document = EpubPackageReader::loadXml($utf8, $name);
        } catch (EpubReadException $e) {
            throw new EditorException($e->getMessage(), 0, $e);
        }
        $declaration = preg_match('/^<\?xml\s[^>]*\?>/', $utf8, $match) ? $match[0] : null;

        return new self($name, $document, $text, $declaration);
    }

    /**
     * The text with "utf-8" in place of another encoding its XML declaration names: DOM reads the bytes per the
     * declaration, and they are UTF-8 (EpubText).
     */
    private static function withUtf8Declaration(string $text): string
    {
        return preg_replace_callback(
            '/^(<\?xml\s[^>]*?\bencoding\s*=\s*)(["\'])([^"\']*)\2/',
            static fn (array $match): string => preg_match('/^utf-?8$/i', $match[3]) ? $match[0] : $match[1] . $match[2] . 'utf-8' . $match[2],
            $text,
            1,
        ) ?? $text;
    }

    /**
     * Whether the document changed since it was loaded.
     */
    public function isChanged(): bool
    {
        return $this->serialize() !== $this->loaded;
    }

    /**
     * Writes the file back into the working copy when the document changed.
     *
     * @return bool whether it was written
     */
    public function save(EpubWorkingCopy $copy): bool
    {
        $serialized = $this->serialize();
        if ($serialized === $this->loaded) {
            return false;
        }
        $copy->write($this->name, $this->text->encode($this->withOriginalLines($serialized)));

        return true;
    }

    /**
     * The text to write: DOM's, with the file's own line wherever DOM's line says the same in another form, so that
     * a change rewrites only its own lines. Kept only when it reads back as the very same document; else DOM's text.
     */
    private function withOriginalLines(string $serialized): string
    {
        // The file's declaration line as it is written (UTF-8): never kept with another encoding
        $kept = OriginalLines::keep(self::withUtf8Declaration($this->text->text), $serialized, XmlWellFormednessChecker::hasXhtmlDoctype($serialized));
        if ($kept === null || $kept === $serialized) {
            return $serialized;
        }
        try {
            $document = EpubPackageReader::loadXml($kept, $this->name);
        } catch (EpubReadException) {
            return $serialized;
        }
        $document->encoding = 'UTF-8';

        return $document->saveXML() === $this->document->saveXML() ? $kept : $serialized;
    }

    /**
     * The text the document would be written as: DOM's serialisation, with the declaration (its encoding UTF-8) and
     * the final line break of the file as they were.
     */
    private function serialize(): string
    {
        $xml = (string) $this->document->saveXML();
        $xml = preg_replace('/^<\?xml\s[^>]*\?>\n?/', '', $xml, 1) ?? $xml;
        if ($this->declaration !== null) {
            // The declaration as it was, followed by what followed it (a line break, or nothing)
            $after = preg_match('/^<\?xml\s[^>]*\?>(\s*)/', $this->text->text, $match) ? $match[1] : "\n";
            $xml = $this->declaration . $after . ltrim($xml, "\n");
        }
        $xml = rtrim($xml, "\n");

        return str_ends_with($this->text->text, "\n") ? $xml . "\n" : $xml;
    }
}
