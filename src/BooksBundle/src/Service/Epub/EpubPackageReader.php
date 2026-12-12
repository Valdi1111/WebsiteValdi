<?php

namespace App\BooksBundle\Service\Epub;

use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Model\Epub\EpubEntryReader;
use App\BooksBundle\Model\Epub\EpubPackage;

/**
 * Finds and parses the package document (OPF) of an EPUB: META-INF/container.xml gives its path, then the manifest
 * and the metadata element are read with namespace-aware XPath, whatever prefixes the file uses.
 */
class EpubPackageReader
{
    private const string NS_CONTAINER = 'urn:oasis:names:tc:opendocument:xmlns:container';
    private const string OPF_MEDIA_TYPE = 'application/oebps-package+xml';

    public function read(EpubEntryReader $archive): EpubPackage
    {
        $container = $archive->read('META-INF/container.xml');
        if ($container === null) {
            throw new EpubReadException('The EPUB has no META-INF/container.xml.');
        }
        $opfPath = $this->findOpfPath(self::loadXml($container, 'META-INF/container.xml'));

        $opf = $archive->read($opfPath);
        if ($opf === null) {
            throw new EpubReadException(sprintf('The package document "%s" named by container.xml does not exist.', $opfPath));
        }
        $document = self::loadXml($opf, $opfPath);
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('opf', EpubPackage::NS_OPF);
        $xpath->registerNamespace('dc', EpubPackage::NS_DC);

        $package = $document->documentElement;
        // Some EPUB 2 files put the package elements in no namespace: match by local name
        $metadata = $xpath->query('/*[local-name()="package"]/*[local-name()="metadata"]')->item(0);
        $opfDir = EpubPackage::dirname($opfPath);

        $manifest = [];
        foreach ($xpath->query('/*[local-name()="package"]/*[local-name()="manifest"]/*[local-name()="item"]') as $item) {
            /** @var \DOMElement $item */
            $id = $item->getAttribute('id');
            $href = $item->getAttribute('href');
            if ($id === '' || $href === '') {
                continue;
            }
            $properties = trim($item->getAttribute('properties'));
            $manifest[$id] = [
                'id' => $id,
                'href' => $href,
                'path' => EpubPackage::resolveHref($opfDir, $href),
                'media_type' => strtolower(trim($item->getAttribute('media-type'))),
                'properties' => $properties === '' ? [] : preg_split('/\s+/', $properties),
            ];
        }

        $guide = [];
        foreach ($xpath->query('/*[local-name()="package"]/*[local-name()="guide"]/*[local-name()="reference"]') as $reference) {
            /** @var \DOMElement $reference */
            $type = strtolower(trim($reference->getAttribute('type')));
            if ($type !== '' && !isset($guide[$type]) && $reference->getAttribute('href') !== '') {
                $guide[$type] = $reference->getAttribute('href');
            }
        }

        $spine = [];
        $spineElement = $xpath->query('/*[local-name()="package"]/*[local-name()="spine"]')->item(0);
        if ($spineElement instanceof \DOMElement) {
            foreach ($xpath->query('*[local-name()="itemref"]', $spineElement) as $itemref) {
                /** @var \DOMElement $itemref */
                $idref = trim($itemref->getAttribute('idref'));
                if ($idref !== '') {
                    $spine[] = ['idref' => $idref, 'linear' => strtolower(trim($itemref->getAttribute('linear'))) !== 'no'];
                }
            }
        }
        $spineTocId = $spineElement instanceof \DOMElement ? trim($spineElement->getAttribute('toc')) : '';

        return new EpubPackage(
            $opfPath,
            trim($package->getAttribute('version')),
            trim($package->getAttribute('unique-identifier')),
            $document,
            $xpath,
            $metadata instanceof \DOMElement ? $metadata : null,
            $manifest,
            $guide,
            $spine,
            $spineTocId === '' ? null : $spineTocId,
        );
    }

    /**
     * Parses an XML entry of the book. External entities and network access stay off (no LIBXML_NOENT, LIBXML_NONET);
     * libxml errors are collected and turned into one exception instead of PHP warnings.
     */
    public static function loadXml(string $xml, string $name): \DOMDocument
    {
        // A UTF-8 byte order mark before the XML declaration is legal but makes some parsers stumble
        if (str_starts_with($xml, "\xEF\xBB\xBF")) {
            $xml = substr($xml, 3);
        }
        // A truncated file: DOMDocument::loadXML() refuses an empty string with a ValueError
        if (trim($xml) === '') {
            throw new EpubReadException(sprintf('"%s" is empty.', $name));
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadXML($xml, LIBXML_NONET);
            $errors = libxml_get_errors();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded || $document->documentElement === null) {
            $first = $errors[0] ?? null;
            throw new EpubReadException(sprintf(
                '"%s" is not well-formed XML%s.',
                $name,
                $first ? sprintf(' (line %d: %s)', $first->line, trim($first->message)) : '',
            ));
        }

        return $document;
    }

    private function findOpfPath(\DOMDocument $container): string
    {
        $xpath = new \DOMXPath($container);
        $xpath->registerNamespace('c', self::NS_CONTAINER);
        $rootfiles = $xpath->query('//c:rootfile');
        if ($rootfiles->length === 0) {
            $rootfiles = $xpath->query('//*[local-name()="rootfile"]');
        }
        $fallback = null;
        foreach ($rootfiles as $rootfile) {
            /** @var \DOMElement $rootfile */
            $path = trim($rootfile->getAttribute('full-path'));
            if ($path === '') {
                continue;
            }
            // The first rootfile of the package type is the default rendition
            if ($rootfile->getAttribute('media-type') === self::OPF_MEDIA_TYPE) {
                return EpubPackage::resolveHref('', $path);
            }
            $fallback ??= $path;
        }
        if ($fallback === null) {
            throw new EpubReadException('META-INF/container.xml names no package document.');
        }

        return EpubPackage::resolveHref('', $fallback);
    }
}
