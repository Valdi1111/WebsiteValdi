<?php

namespace App\BooksBundle\Model\Epub;

/**
 * Small changes to a document loaded with EpubXmlFile that keep the layout of the file, as a person editing it by hand
 * would: a new element is indented like the element it follows, a removed element takes its indentation with it (no
 * empty line stays). DOM's formatOutput would indent the whole file again instead.
 */
final class EpubXmlNodes
{
    /** The characters JavaScript's String.prototype.trim() strips: white space, line terminators, U+FEFF, every Zs */
    private const string TRIMMED = '[\x{9}-\x{D}\x{FEFF}\x{2028}\x{2029}\p{Zs}]';

    /**
     * A text without the white space around it, as the editor page trims it (String.prototype.trim()): PHP's trim()
     * strips ASCII white space only, so a value the page sends back unchanged ("The Book" from "The Book\u{3000}")
     * would compare as changed and be written. Not "\s" under /u, which also takes U+0085 and U+180E that JavaScript
     * keeps.
     */
    public static function trim(string $text): string
    {
        return preg_replace('/^' . self::TRIMMED . '+|' . self::TRIMMED . '+$/u', '', $text) ?? trim($text);
    }

    /**
     * A new element in the namespace of $like, written the way $like is written: with its prefix ("opf:meta" in a
     * package whose elements are prefixed), or without a prefix in a file that uses a default namespace.
     *
     * createElementNS() is not enough for the second case: once inserted, libxml writes the element with the nearest
     * prefix declared for its namespace, and Calibre declares xmlns:opf on <metadata>, so a new meta would become
     * "<opf:meta>". An element created without a namespace is written without a prefix, and is in the default
     * namespace when the file is read again. Until then XPath finds it by local-name() only: keep a reference to it.
     */
    public static function element(\DOMElement $like, string $localName, ?string $text = null): \DOMElement
    {
        $document = $like->ownerDocument;
        $element = $like->prefix !== null && $like->prefix !== ''
            ? $document->createElementNS((string) $like->namespaceURI, $like->prefix . ':' . $localName)
            : $document->createElement($localName);
        if ($text !== null) {
            // Not createElement($name, $value): that one does not escape "&"
            $element->appendChild($document->createTextNode($text));
        }

        return $element;
    }

    /**
     * Replaces the content of an element with a text.
     */
    public static function setText(\DOMElement $element, string $text): void
    {
        while ($element->firstChild !== null) {
            $element->removeChild($element->firstChild);
        }
        $element->appendChild($element->ownerDocument->createTextNode($text));
    }

    /**
     * The white space just before a node (a line break and its indentation), or null when the node is not preceded by
     * a text node made of white space only.
     */
    public static function indentation(\DOMNode $node): ?string
    {
        $previous = $node->previousSibling;

        return $previous instanceof \DOMText && !$previous instanceof \DOMCdataSection && trim($previous->data) === '' ? $previous->data : null;
    }

    /**
     * Inserts $new just after $reference, preceded by the white space that precedes $reference.
     */
    public static function insertAfter(\DOMNode $new, \DOMNode $reference): void
    {
        $parent = $reference->parentNode ?? throw new \LogicException('The reference node is not in a document.');
        $indentation = self::indentation($reference);
        // Elements on both sides: libxml merges a text node into a text node next to it, never into an element
        $parent->insertBefore($new, $reference->nextSibling);
        if ($indentation !== null) {
            $parent->insertBefore($parent->ownerDocument->createTextNode($indentation), $new);
        }
    }

    /**
     * Inserts $new just before $reference, followed by the white space that precedes $reference.
     */
    public static function insertBefore(\DOMNode $new, \DOMNode $reference): void
    {
        $parent = $reference->parentNode ?? throw new \LogicException('The reference node is not in a document.');
        $indentation = self::indentation($reference);
        $parent->insertBefore($new, $reference);
        if ($indentation !== null) {
            $parent->insertBefore($parent->ownerDocument->createTextNode($indentation), $reference);
        }
    }

    /**
     * Removes a node and the white space that precedes it.
     */
    public static function remove(\DOMNode $node): void
    {
        $parent = $node->parentNode;
        if ($parent === null) {
            return;
        }
        if (self::indentation($node) !== null) {
            $parent->removeChild($node->previousSibling);
        }
        $parent->removeChild($node);
    }

    /**
     * The element children of an element, in document order.
     *
     * @return list<\DOMElement>
     */
    public static function childElements(\DOMElement $element, ?string $localName = null): array
    {
        $children = [];
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement && ($localName === null || $child->localName === $localName)) {
                $children[] = $child;
            }
        }

        return $children;
    }

    /**
     * The text of an element as a reader shows it: white space collapsed, a line break (<br/>) as a space, the ruby
     * annotations (<rt>, <rp>) left out, and the named entities a page without its DTD keeps as references (&nbsp;
     * in an XHTML 1.1 page) turned into their characters.
     */
    public static function text(\DOMNode $node): string
    {
        return trim(preg_replace('/\s+/u', ' ', self::rawText($node)) ?? '');
    }

    private static function rawText(\DOMNode $node): string
    {
        $text = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $text .= $child->data;
            } elseif ($child instanceof \DOMEntityReference) {
                $text .= html_entity_decode('&' . $child->nodeName . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
            } elseif ($child instanceof \DOMElement) {
                $text .= match ($child->localName) {
                    'br' => ' ',
                    'rt', 'rp' => '',
                    default => self::rawText($child),
                };
            }
        }

        return $text;
    }
}
