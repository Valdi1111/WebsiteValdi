<?php

namespace App\BooksBundle\Service\Epub;

use App\BooksBundle\Model\Epub\EpubArchive;
use App\BooksBundle\Model\Epub\EpubCover;
use App\BooksBundle\Model\Epub\EpubCreator;
use App\BooksBundle\Model\Epub\EpubMetadata;
use App\BooksBundle\Model\Epub\EpubPackage;

/**
 * Reads the metadata and the cover of an EPUB from its package document.
 *
 * Every Dublin Core element may appear more than once; the rules pick the right one instead of the first:
 * - identifier: the dc:identifier the package names as unique-identifier, else the first;
 * - title: the dc:title refined as title-type "main", else the first;
 * - creators: every dc:creator, with its role and file-as from EPUB 3 refinements or EPUB 2 opf: attributes (whatever
 *   the package version: some EPUB 3 files still use opf:role), sorted by display-seq when the file gives one; then
 *   every dc:contributor (translators, editors, illustrators are often there) except the book producer "bkp", which
 *   Calibre adds for itself; an exact repetition (same name, role and kind) is kept once. EpubMetadata::getAuthors()
 *   keeps the authors, deduplicated;
 * - publication: the dc:date with opf:event "publication", else the first dc:date without an event; never a date
 *   tagged with another event (EPUB 2 files often carry only a "modification" date);
 * - modified: the dcterms:modified meta, else the dc:date with opf:event "modification";
 * - series: belongs-to-collection of collection-type "series" (or without a type) with its group-position (EPUB 3),
 *   else calibre:series and calibre:series_index; the index only when it is a number;
 * - cover: see findCover().
 */
class EpubMetadataExtractor
{
    private const int MAX_TEXT_LENGTH = 255;
    /** Cap for the XHTML page the guide marks as cover */
    private const int MAX_COVER_PAGE_BYTES = 2 * 1024 * 1024;

    /** Covers are raster images: an SVG cover would need its own sanitising, and thumbnails need a raster */
    private const array IMAGE_MEDIA_TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
    ];

    public function __construct(private readonly EpubPackageReader $packageReader)
    {
    }

    /**
     * @throws \App\BooksBundle\Exception\EpubReadException when the file is not a readable EPUB
     */
    public function extractFromFile(string $path): EpubMetadata
    {
        $archive = EpubArchive::open($path);
        try {
            return $this->extract($archive);
        } finally {
            $archive->close();
        }
    }

    public function extract(EpubArchive $archive): EpubMetadata
    {
        $package = $this->packageReader->read($archive);
        $metadata = $package->metadata;
        if ($metadata === null) {
            return new EpubMetadata(null, null, [], null, null, null, null, null, null, null, $this->findCover($archive, $package, []));
        }

        $xpath = $package->xpath;
        $refines = [];
        $properties = [];
        $named = [];
        foreach ($xpath->query('.//*[local-name()="meta"]', $metadata) as $meta) {
            /** @var \DOMElement $meta */
            $property = trim($meta->getAttribute('property'));
            $refined = ltrim(trim($meta->getAttribute('refines')), '#');
            if ($property !== '') {
                $value = self::text($meta->textContent);
                if ($value === null) {
                    continue;
                }
                if ($refined !== '') {
                    $refines[$refined][$property][] = $value;
                } else {
                    $properties[$property][] = ['value' => $value, 'id' => $meta->getAttribute('id')];
                }
            } elseif ($meta->getAttribute('name') !== '' && !isset($named[$meta->getAttribute('name')])) {
                $named[$meta->getAttribute('name')] = trim($meta->getAttribute('content'));
            }
        }
        $refinement = static fn (\DOMElement $element, string $property): ?string => $element->getAttribute('id') !== ''
            ? ($refines[$element->getAttribute('id')][$property][0] ?? null)
            : null;

        $dc = static fn (string $name): array => array_values(array_filter(
            iterator_to_array($xpath->query('.//dc:' . $name, $metadata)),
            static fn (\DOMElement $element): bool => self::text($element->textContent) !== null,
        ));

        // Identifier
        $identifiers = $dc('identifier');
        $identifier = null;
        foreach ($identifiers as $element) {
            if ($package->uniqueIdentifierId !== '' && $element->getAttribute('id') === $package->uniqueIdentifierId) {
                $identifier = $element;
                break;
            }
        }
        $identifier ??= $identifiers[0] ?? null;

        // Title
        $titles = $dc('title');
        $title = null;
        foreach ($titles as $element) {
            if (strtolower($refinement($element, 'title-type') ?? '') === 'main') {
                $title = $element;
                break;
            }
        }
        $title ??= $titles[0] ?? null;

        // Creators, then contributors
        $people = function (string $name, bool $contributor) use ($dc, $refinement): array {
            $entries = [];
            foreach ($dc($name) as $position => $element) {
                $role = strtolower(trim($element->getAttributeNS(EpubPackage::NS_OPF, 'role') ?: ($refinement($element, 'role') ?? '')));
                if ($contributor && $role === 'bkp') {
                    continue;
                }
                $fileAs = $element->getAttributeNS(EpubPackage::NS_OPF, 'file-as') ?: ($refinement($element, 'file-as') ?? '');
                $sequence = $refinement($element, 'display-seq');
                $entries[] = [
                    'creator' => new EpubCreator(self::text($element->textContent), $role ?: null, self::text($fileAs), $contributor),
                    'sequence' => is_numeric($sequence) ? (int) $sequence : PHP_INT_MAX,
                    'position' => $position,
                ];
            }
            usort($entries, static fn (array $a, array $b): int => [$a['sequence'], $a['position']] <=> [$b['sequence'], $b['position']]);

            return array_map(static fn (array $entry): EpubCreator => $entry['creator'], $entries);
        };
        // The same person with the same role listed twice is kept once (some files repeat their dc:creator)
        $creators = [];
        foreach ([...$people('creator', false), ...$people('contributor', true)] as $creator) {
            $creators[mb_strtolower($creator->name) . '|' . $creator->role . '|' . (int) $creator->contributor] ??= $creator;
        }
        $creators = array_values($creators);

        // Dates
        $publication = null;
        $modification = null;
        $withoutEvent = null;
        foreach ($dc('date') as $element) {
            $event = strtolower(trim($element->getAttributeNS(EpubPackage::NS_OPF, 'event')));
            $value = self::text($element->textContent);
            if ($event === 'publication') {
                $publication ??= $value;
            } elseif ($event === 'modification') {
                $modification ??= $value;
            } elseif ($event === '') {
                $withoutEvent ??= $value;
            }
        }
        $modified = $properties['dcterms:modified'][0]['value'] ?? $modification;
        $series = $this->findSeries($properties, $refines, $named);

        return new EpubMetadata(
            identifier: $identifier ? self::text($identifier->textContent) : null,
            title: $title ? self::text($title->textContent) : null,
            creators: $creators,
            publisher: self::text(($dc('publisher')[0] ?? null)?->textContent),
            language: self::text(($dc('language')[0] ?? null)?->textContent),
            rights: self::text(($dc('rights')[0] ?? null)?->textContent),
            publication: self::parseDay($publication ?? $withoutEvent),
            modified: self::parseInstant($modified),
            series: $series['name'],
            seriesIndex: $series['index'],
            cover: $this->findCover($archive, $package, $named),
        );
    }

    /**
     * The cover image, trying in order:
     * 1. the manifest item with the "cover-image" property (EPUB 3);
     * 2. <meta name="cover"> naming a manifest item by id, or (a common mistake) by href (EPUB 2);
     * 3. the first image of the page the guide marks as "cover";
     * 4. an image of the manifest with "cover" in its id or file name.
     * A rule whose image is missing from the archive, or is not a raster image (by media type or extension), is skipped.
     * The media type is the declared one: BookCoverLoader checks the real bytes before serving them.
     *
     * @param array<string, string> $named EPUB 2 metas, name => content
     */
    public function findCover(EpubArchive $archive, EpubPackage $package, array $named): ?EpubCover
    {
        $isImage = static fn (array $item): bool => in_array($item['media_type'], self::IMAGE_MEDIA_TYPES, true)
            || ($item['media_type'] === '' && isset(self::IMAGE_MEDIA_TYPES[strtolower(pathinfo($item['path'], PATHINFO_EXTENSION))]));
        $cover = static fn (array $item, string $source): ?EpubCover => $isImage($item) && $archive->has($item['path'])
            ? new EpubCover($archive->getRealName($item['path']) ?? $item['path'], $item['media_type'] ?: (string) self::guessMediaType($item['path']), $source)
            : null;

        foreach ($package->manifest as $item) {
            if (in_array('cover-image', $item['properties'], true) && ($found = $cover($item, EpubCover::SOURCE_COVER_IMAGE))) {
                return $found;
            }
        }

        $metaCover = trim($named['cover'] ?? '');
        if ($metaCover !== '') {
            $item = $package->manifest[$metaCover] ?? $package->findItemByPath(EpubPackage::resolveHref($package->getOpfDir(), $metaCover));
            if ($item !== null && ($found = $cover($item, EpubCover::SOURCE_META))) {
                return $found;
            }
        }

        if (isset($package->guide['cover']) && ($found = $this->findGuidePageImage($archive, $package, $package->guide['cover']))) {
            return $found;
        }

        foreach ($package->manifest as $id => $item) {
            if ((stripos((string) $id, 'cover') !== false || stripos(basename($item['path']), 'cover') !== false)
                && ($found = $cover($item, EpubCover::SOURCE_NAME))) {
                return $found;
            }
        }

        return null;
    }

    private function findGuidePageImage(EpubArchive $archive, EpubPackage $package, string $href): ?EpubCover
    {
        $pagePath = EpubPackage::resolveHref($package->getOpfDir(), $href);
        try {
            $page = $archive->read($pagePath, self::MAX_COVER_PAGE_BYTES);
        } catch (\App\BooksBundle\Exception\EpubReadException) {
            return null;
        }
        // A regex and not an XML parser: cover pages are often not well-formed
        if ($page === null || !preg_match('/<(?:img|image)\b[^>]*?\s(?:src|xlink:href|href)\s*=\s*["\']([^"\']+)["\']/i', $page, $match)) {
            return null;
        }
        $imagePath = EpubPackage::resolveHref(EpubPackage::dirname($pagePath), html_entity_decode($match[1], ENT_QUOTES | ENT_XML1));
        $item = $package->findItemByPath($imagePath);
        $mediaType = $item !== null && $item['media_type'] !== '' ? $item['media_type'] : self::guessMediaType($imagePath);
        if ($mediaType === null || !in_array($mediaType, self::IMAGE_MEDIA_TYPES, true) || !$archive->has($imagePath)) {
            return null;
        }

        return new EpubCover($archive->getRealName($imagePath) ?? $imagePath, $mediaType, EpubCover::SOURCE_GUIDE_PAGE);
    }

    /**
     * @param array<string, list<array{value: string, id: string}>> $properties
     * @param array<string, array<string, list<string>>>          $refines
     * @param array<string, string>                                $named
     *
     * @return array{name: ?string, index: ?string}
     */
    private function findSeries(array $properties, array $refines, array $named): array
    {
        // A collection of another type (e.g. a "set" of several series) is not the series of the book
        $collections = array_values(array_filter(
            $properties['belongs-to-collection'] ?? [],
            static fn (array $collection): bool => in_array(strtolower($refines[$collection['id']]['collection-type'][0] ?? 'series'), ['series'], true),
        ));
        if ($collections !== []) {
            $collection = $collections[0];

            return [
                'name' => self::text($collection['value']),
                'index' => self::seriesIndex($collection['id'] !== '' ? ($refines[$collection['id']]['group-position'][0] ?? null) : null),
            ];
        }
        $name = self::text($named['calibre:series'] ?? null);

        return ['name' => $name, 'index' => $name === null ? null : self::seriesIndex($named['calibre:series_index'] ?? null)];
    }

    /**
     * Day of a W3CDTF date ("2021", "2021-03", "2021-03-25", "2021-3-5", "2021-03-25T04:00:00+09:00"), at midnight in
     * the default timezone. The day is taken as written, without converting the time zone. Years before 1000 (Calibre
     * writes 0101-01-01 for an unknown date) and impossible dates give null.
     */
    public static function parseDay(?string $value): ?\DateTimeImmutable
    {
        if ($value === null || !preg_match('/^\s*(\d{4})(?:-(\d{1,2})(?:-(\d{1,2}))?)?(?:\z|[T\s])/', $value, $match)) {
            return null;
        }
        $year = (int) $match[1];
        $month = ($match[2] ?? '') !== '' ? (int) $match[2] : 1;
        $day = ($match[3] ?? '') !== '' ? (int) $match[3] : 1;
        if ($year < 1000 || !checkdate($month, $day, $year)) {
            return null;
        }

        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }

    /**
     * Instant of a W3CDTF date-time, in UTC. A value without a time zone is read as UTC; a date without a time is
     * midnight UTC of that day.
     */
    public static function parseInstant(?string $value): ?\DateTimeImmutable
    {
        $value = trim((string) $value);
        $utc = new \DateTimeZone('UTC');
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?$/i', $value, $match)) {
            // DateTimeImmutable would roll an impossible date or time over ("02-30" becomes March 2nd)
            if ((int) $match[1] < 1000 || !checkdate((int) $match[2], (int) $match[3], (int) $match[1])
                || (int) $match[4] > 23 || (int) $match[5] > 59 || (int) ($match[6] ?? 0) > 59) {
                return null;
            }
            try {
                return (new \DateTimeImmutable($value, $utc))->setTimezone($utc);
            } catch (\Exception) {
                return null;
            }
        }
        $day = self::parseDay($value);

        return $day === null ? null : new \DateTimeImmutable($day->format('Y-m-d'), $utc);
    }

    private static function seriesIndex(?string $index): ?string
    {
        $index = self::text($index);
        if ($index === null) {
            return null;
        }
        if (!is_numeric($index) || (float) $index < 0 || (float) $index >= 10000) {
            return null;
        }

        // "1.0" (Calibre) and "1" are the same volume; the column keeps two decimals ("7.5")
        return rtrim(rtrim(number_format((float) $index, 2, '.', ''), '0'), '.');
    }

    /**
     * Text of an element with its whitespace collapsed, cut to the column length; null when empty.
     */
    private static function text(?string $value): ?string
    {
        $value = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');

        return $value === '' ? null : mb_substr($value, 0, self::MAX_TEXT_LENGTH);
    }

    private static function guessMediaType(string $path): ?string
    {
        return self::IMAGE_MEDIA_TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
    }
}
