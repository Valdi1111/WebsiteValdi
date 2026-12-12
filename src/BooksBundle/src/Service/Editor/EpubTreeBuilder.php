<?php

namespace App\BooksBundle\Service\Editor;

use App\BooksBundle\Model\Epub\EpubEncryption;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;

/**
 * The files of a working copy as the editor's Book Browser shows them, like Sigil: each file in a virtual group
 * from its media type (Text, Styles, Images, Fonts, Audio, Video, Misc), the package document and the NCX apart,
 * the Text files in spine order. The real path stays the path of the file.
 */
class EpubTreeBuilder
{
    public const string GROUP_TEXT = 'text';
    public const string GROUP_STYLES = 'styles';
    public const string GROUP_IMAGES = 'images';
    public const string GROUP_FONTS = 'fonts';
    public const string GROUP_AUDIO = 'audio';
    public const string GROUP_VIDEO = 'video';
    public const string GROUP_PACKAGE = 'package';
    public const string GROUP_MISC = 'misc';

    /** Extensions of the files that open as text in the editor */
    public const array TEXT_EXTENSIONS = ['xhtml', 'html', 'htm', 'css', 'opf', 'ncx', 'xml', 'svg', 'js', 'txt', 'smil'];

    /** Media types of the files that are not in the manifest, from their extension */
    private const array MEDIA_TYPES = [
        'xhtml' => 'application/xhtml+xml',
        'html' => 'text/html',
        'htm' => 'text/html',
        'css' => 'text/css',
        'opf' => 'application/oebps-package+xml',
        'ncx' => 'application/x-dtbncx+xml',
        'xml' => 'application/xml',
        'svg' => 'image/svg+xml',
        'js' => 'text/javascript',
        'txt' => 'text/plain',
        'smil' => 'application/smil+xml',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'mp3' => 'audio/mpeg',
        'm4a' => 'audio/mp4',
        'ogg' => 'audio/ogg',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
    ];

    /** The folder of each group in a book that has no file of it yet, under the package document's (Sigil's names) */
    private const array GROUP_FOLDERS = [
        self::GROUP_TEXT => 'Text',
        self::GROUP_STYLES => 'Styles',
        self::GROUP_IMAGES => 'Images',
        self::GROUP_FONTS => 'Fonts',
        self::GROUP_AUDIO => 'Audio',
        self::GROUP_VIDEO => 'Video',
        self::GROUP_MISC => 'Misc',
    ];

    /**
     * @param list<string> $modified names of the entries whose content changed (or that were added)
     *
     * @return list<array{
     *     path: string, media_type: string, size: int, group: string, manifest_id: ?string, spine_index: ?int,
     *     linear: ?bool, text: bool, modified: bool, added: bool, original: ?string, obfuscated: bool,
     *     in_manifest: bool, nav: bool, cover: bool
     * }> in display order: the groups in the order above, the spine order inside Text, else the zip order.
     *   modified: the file differs from the last save in any way (content, added, renamed); added: it was added
     *   since; original: its name at the last save when it was renamed or moved since; size: as it is now; nav: the
     *   navigation document of an EPUB 3; cover: the cover image (cover-image, or EPUB 2's <meta name="cover">)
     */
    public function build(EpubWorkingCopy $copy, ?EpubPackage $package, EpubEncryption $encryption, array $modified): array
    {
        $modified = array_flip($copy->getChangedNames($modified));
        $spineIndexes = [];
        if ($package !== null) {
            foreach ($package->spine as $index => $itemref) {
                $spineIndexes[$itemref['idref']] ??= ['index' => $index, 'linear' => $itemref['linear']];
            }
        }

        $coverIds = [];
        if ($package?->metadata !== null) {
            foreach ($package->xpath->query('.//*[local-name()="meta"][@name="cover"]', $package->metadata) ?: [] as $meta) {
                /** @var \DOMElement $meta */
                $coverIds[trim($meta->getAttribute('content'))] = true;
            }
        }

        $files = [];
        foreach ($copy->getEntries() as $position => $entry) {
            $name = $entry['name'];
            $item = $package?->findItemByPath($name);
            $isPackage = $package !== null && strcasecmp($name, $package->opfPath) === 0;
            $mediaType = $isPackage ? 'application/oebps-package+xml' : ($item['media_type'] ?? self::guessMediaType($name));
            $spine = $item !== null ? ($spineIndexes[$item['id']] ?? null) : null;
            $path = $copy->getDir() . '/' . $name;
            $size = is_file($path) ? filesize($path) : false;
            $files[] = [
                'path' => $name,
                'media_type' => $mediaType,
                'size' => $size === false ? max($entry['size'], 0) : $size,
                'group' => self::groupOf($name, $mediaType, $isPackage),
                'manifest_id' => $item['id'] ?? null,
                'spine_index' => $spine['index'] ?? null,
                'linear' => $spine['linear'] ?? null,
                'text' => self::isText($name, $mediaType),
                'modified' => isset($modified[$name]),
                'added' => $entry['size'] === EpubWorkingCopy::ADDED_SIZE,
                'original' => $entry['original'] ?? null,
                'obfuscated' => $encryption->getObfuscation($name) !== null,
                'in_manifest' => $item !== null || $isPackage,
                'nav' => in_array('nav', $item['properties'] ?? [], true),
                'cover' => $item !== null && (in_array('cover-image', $item['properties'], true) || isset($coverIds[$item['id']])),
                'position' => $position,
            ];
        }

        $groupOrder = array_flip([
            self::GROUP_TEXT, self::GROUP_STYLES, self::GROUP_IMAGES, self::GROUP_FONTS, self::GROUP_AUDIO,
            self::GROUP_VIDEO, self::GROUP_PACKAGE, self::GROUP_MISC,
        ]);
        usort($files, static fn (array $a, array $b): int => [
            $groupOrder[$a['group']],
            $a['spine_index'] ?? PHP_INT_MAX,
            $a['position'],
        ] <=> [
            $groupOrder[$b['group']],
            $b['spine_index'] ?? PHP_INT_MAX,
            $b['position'],
        ]);

        return array_map(static function (array $file): array {
            unset($file['position']);

            return $file;
        }, $files);
    }

    /**
     * Where a new file of each group goes by default (the editor's "Add files" and "New XHTML file"): the folder of
     * the first file of that group in the manifest (in display order: the first page of the spine for Text), else
     * a folder named after the group next to the package document ("OEBPS/Images"), as Sigil lays a book out.
     *
     * @param list<array{path: string, group: string, in_manifest: bool}> $files build()'s
     *
     * @return array<string, string> group => folder, without a trailing slash ("" for the root)
     */
    public static function defaultFolders(array $files, ?EpubPackage $package): array
    {
        $opfDir = $package?->getOpfDir() ?? '';
        $folders = [];
        foreach (self::GROUP_FOLDERS as $group => $folder) {
            $folders[$group] = ltrim($opfDir . '/' . $folder, '/');
        }
        $found = [];
        foreach ($files as $file) {
            $group = $file['group'];
            // A text file of the spine first: the nav often sits apart from the chapters
            if (isset($found[$group]) || !isset(self::GROUP_FOLDERS[$group]) || !$file['in_manifest'] || ($group === self::GROUP_TEXT && ($file['spine_index'] ?? null) === null)) {
                continue;
            }
            $folders[$group] = EpubPackage::dirname($file['path']);
            $found[$group] = true;
        }

        return $folders;
    }

    /**
     * The group a new file of that name goes into, from its extension (Misc when unknown).
     */
    public static function groupOfName(string $name): string
    {
        return self::groupOf($name, self::guessMediaType($name), false);
    }

    /**
     * Media type of a file from its extension (application/octet-stream when unknown).
     */
    public static function guessMediaType(string $name): string
    {
        return self::MEDIA_TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    /**
     * Media type of an entry: the package document's own, else the one its manifest declares, else the one of its
     * extension.
     */
    public static function mediaTypeOf(string $name, ?EpubPackage $package): string
    {
        if ($package !== null && strcasecmp($name, $package->opfPath) === 0) {
            return 'application/oebps-package+xml';
        }

        return $package?->findItemByPath($name)['media_type'] ?? self::guessMediaType($name);
    }

    /**
     * Whether an entry of the working copy opens as text in the editor (isText() with its media type): the files a
     * change made on the server may rewrite.
     */
    public static function isTextEntry(string $name, ?EpubPackage $package): bool
    {
        return self::isText($name, self::mediaTypeOf($name, $package));
    }

    /**
     * Whether the file opens as text in the editor. "mimetype" never does: the Save always writes it.
     */
    public static function isText(string $name, string $mediaType): bool
    {
        if ($name === 'mimetype') {
            return false;
        }
        if (in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::TEXT_EXTENSIONS, true)) {
            return true;
        }

        return str_starts_with($mediaType, 'text/')
            || in_array($mediaType, ['application/xhtml+xml', 'application/xml', 'application/oebps-package+xml', 'application/x-dtbncx+xml', 'image/svg+xml', 'application/smil+xml'], true);
    }

    private static function groupOf(string $name, string $mediaType, bool $isPackage): string
    {
        if ($isPackage || $mediaType === 'application/oebps-package+xml' || $mediaType === 'application/x-dtbncx+xml') {
            return self::GROUP_PACKAGE;
        }
        if (str_starts_with($name, 'META-INF/') || $name === 'mimetype') {
            return self::GROUP_MISC;
        }
        if ($mediaType === 'application/xhtml+xml' || $mediaType === 'text/html') {
            return self::GROUP_TEXT;
        }
        if ($mediaType === 'text/css') {
            return self::GROUP_STYLES;
        }
        if (str_starts_with($mediaType, 'image/')) {
            return self::GROUP_IMAGES;
        }
        if (str_starts_with($mediaType, 'font/') || str_contains($mediaType, 'font') || str_contains($mediaType, 'opentype')) {
            return self::GROUP_FONTS;
        }
        if (str_starts_with($mediaType, 'audio/')) {
            return self::GROUP_AUDIO;
        }
        if (str_starts_with($mediaType, 'video/')) {
            return self::GROUP_VIDEO;
        }

        return self::GROUP_MISC;
    }
}
