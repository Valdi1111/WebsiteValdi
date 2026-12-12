<?php

namespace App\BooksBundle\Model\Epub;

/**
 * The package document (OPF) of an EPUB, parsed: where it is, its version, its metadata element, its manifest and
 * its spine.
 *
 * Paths are zip entry names from the root of the archive (e.g. "OEBPS/Images/cover.jpg"); manifest hrefs are
 * resolved against the folder of the package document.
 */
class EpubPackage
{
    public const string NS_OPF = 'http://www.idpf.org/2007/opf';
    public const string NS_DC = 'http://purl.org/dc/elements/1.1/';

    /**
     * @param array<string, array{id: string, href: string, path: string, media_type: string, properties: list<string>}> $manifest items by id
     */
    public function __construct(
        public readonly string       $opfPath,
        public readonly string       $version,
        public readonly string       $uniqueIdentifierId,
        public readonly \DOMDocument $document,
        public readonly \DOMXPath    $xpath,
        public readonly ?\DOMElement $metadata,
        public readonly array        $manifest,
        /** type => href of the EPUB 2 guide references, lower-cased types */
        public readonly array        $guide,
        /** @var list<array{idref: string, linear: bool}> the spine, in reading order */
        public readonly array        $spine = [],
        /** Manifest id of the NCX (the spine's "toc" attribute), when it has one */
        public readonly ?string      $spineTocId = null,
    ) {
    }

    public function isEpub3(): bool
    {
        return str_starts_with($this->version, '3');
    }

    /**
     * Folder of the package document ("" when it is at the root of the archive).
     */
    public function getOpfDir(): string
    {
        $position = strrpos($this->opfPath, '/');

        return $position === false ? '' : substr($this->opfPath, 0, $position);
    }

    /**
     * Manifest item whose resolved path is $path, if any.
     *
     * @return array{id: string, href: string, path: string, media_type: string, properties: list<string>}|null
     */
    public function findItemByPath(string $path): ?array
    {
        foreach ($this->manifest as $item) {
            if (strcasecmp($item['path'], $path) === 0) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Resolves an href found in a file of the book against that file's folder: URL-decoded, without fragment or
     * query, "." and ".." applied. A leading "/" means the root of the archive.
     */
    public static function resolveHref(string $baseDir, string $href): string
    {
        $href = preg_replace('/[#?].*$/s', '', trim($href)) ?? '';
        $href = rawurldecode($href);
        $parts = [];
        if (!str_starts_with($href, '/') && $baseDir !== '') {
            $parts = explode('/', trim($baseDir, '/'));
        }
        foreach (explode('/', $href) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }

        return implode('/', $parts);
    }

    /**
     * Folder of a path inside the archive ("" for the root).
     */
    public static function dirname(string $path): string
    {
        $position = strrpos($path, '/');

        return $position === false ? '' : substr($path, 0, $position);
    }
}
