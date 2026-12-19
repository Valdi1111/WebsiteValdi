<?php

namespace App\BooksBundle\Service\Editor;

use App\BooksBundle\Model\Epub\EpubXmlFile;

/**
 * Changes to the package document (and the other XML files changed with DOM: the navigation document,
 * encryption.xml) shared by the file operations (BookFileOperations) and the split and merge (BookSplitMerge):
 * elements queried, made in the namespace of their place, inserted on a line of their own with the indentation of
 * their siblings, reordered or removed with their line; the manifest ids of new files, made as Sigil makes them.
 */
trait PackageDocumentEditing
{
    /**
     * A manifest id for a new file, as Sigil makes them: its file name, made a valid XML name, unique in the package
     * document ("cover.jpg", then "cover.jpg_1"...).
     *
     * @param array<string, true> $ids the ids of the package document
     */
    private static function uniqueId(string $name, array $ids): string
    {
        $base = preg_replace('/[^A-Za-z0-9._\-]/', '_', basename($name)) ?? 'item';
        if (!preg_match('/^[A-Za-z_]/', $base)) {
            $base = 'x' . $base;
        }
        $id = $base;
        for ($suffix = 1; isset($ids[$id]); ++$suffix) {
            $id = $base . '_' . $suffix;
        }

        return $id;
    }

    /**
     * @return list<\DOMElement>
     */
    private static function query(EpubXmlFile $file, string $path, ?\DOMNode $context = null): array
    {
        $elements = [];
        foreach ($file->xpath->query($path, $context) ?: [] as $node) {
            if ($node instanceof \DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    /**
     * A new element written like $parent: with its prefix ("opf:item" in an "opf:manifest"), else without one, so
     * that it is in the default namespace of its place once written. Made with the namespace and no prefix, DOM
     * would take any prefix declared for it nearer (<opf:meta> in a <metadata xmlns:opf="…">).
     *
     * @param array<string, string> $attributes
     */
    private static function newElement(\DOMElement $parent, string $localName, array $attributes): \DOMElement
    {
        $document = $parent->ownerDocument;
        $element = $parent->namespaceURI !== null && $parent->prefix !== null && $parent->prefix !== ''
            ? $document->createElementNS($parent->namespaceURI, $parent->prefix . ':' . $localName)
            : $document->createElement($localName);
        foreach ($attributes as $name => $value) {
            $element->setAttribute($name, $value);
        }

        return $element;
    }

    /**
     * Inserts an element after $after (else after the last element child of $parent), on a line of its own with the
     * indentation of its siblings.
     */
    private static function insertElement(\DOMElement $parent, \DOMElement $element, ?\DOMElement $after = null): void
    {
        $document = $parent->ownerDocument;
        $last = null;
        $indent = null;
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMElement) {
                $last = $node;
                $previous = $node->previousSibling;
                if ($indent === null && $previous instanceof \DOMText && trim($previous->data) === '') {
                    $indent = $previous->data;
                }
            }
        }
        $outer = self::indentOf($parent);
        $indent ??= "\n" . $outer . '  ';
        $after ??= $last;
        if ($after === null) {
            // An empty element: the new one on its own line, the end tag on the next
            foreach (iterator_to_array($parent->childNodes) as $node) {
                if ($node instanceof \DOMText && trim($node->data) === '') {
                    $parent->removeChild($node);
                }
            }
            $parent->appendChild($document->createTextNode($indent));
            $parent->appendChild($element);
            $parent->appendChild($document->createTextNode("\n" . $outer));

            return;
        }
        $next = $after->nextSibling;
        $parent->insertBefore($document->createTextNode($indent), $next);
        $parent->insertBefore($element, $next);
    }

    /**
     * Puts the $localName children of $parent in the order given (moving the existing ones, adding the new ones),
     * each on its own line; the other children stay before them.
     *
     * @param list<\DOMElement> $children
     */
    private static function reorderChildren(\DOMElement $parent, string $localName, array $children): void
    {
        $document = $parent->ownerDocument;
        $outer = self::indentOf($parent);
        $indent = null;
        foreach (iterator_to_array($parent->childNodes) as $node) {
            if ($node instanceof \DOMElement && $node->localName === $localName) {
                $previous = $node->previousSibling;
                if ($previous instanceof \DOMText && trim($previous->data) === '') {
                    $indent ??= $previous->data;
                    $parent->removeChild($previous);
                }
                $parent->removeChild($node);
            }
        }
        // The white space before the end tag goes after the last child again
        $last = $parent->lastChild;
        if ($last instanceof \DOMText && trim($last->data) === '') {
            $parent->removeChild($last);
        }
        $indent ??= "\n" . $outer . '  ';
        foreach ($children as $child) {
            $parent->appendChild($document->createTextNode($indent));
            $parent->appendChild($child);
        }
        $parent->appendChild($document->createTextNode("\n" . $outer));
    }

    /**
     * Removes an element with the white space before it (its line).
     */
    private static function removeElement(\DOMElement $element): void
    {
        $previous = $element->previousSibling;
        if ($previous instanceof \DOMText && trim($previous->data) === '') {
            $previous->parentNode?->removeChild($previous);
        }
        $element->parentNode?->removeChild($element);
    }

    /**
     * The indentation of an element: the white space at the start of its line.
     */
    private static function indentOf(\DOMElement $element): string
    {
        $previous = $element->previousSibling;
        if ($previous instanceof \DOMText && trim($previous->data) === '') {
            $position = strrpos($previous->data, "\n");

            return $position === false ? $previous->data : substr($previous->data, $position + 1);
        }

        return '';
    }
}
