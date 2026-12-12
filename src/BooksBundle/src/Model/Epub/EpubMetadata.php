<?php

namespace App\BooksBundle\Model\Epub;

/**
 * Metadata of an EPUB as the library stores them (see EpubMetadataExtractor for the rules).
 */
readonly class EpubMetadata
{
    /**
     * @param list<EpubCreator> $creators every dc:creator in display order, then every dc:contributor but the book
     *                                   producer ("bkp", the tool that made the file)
     */
    public function __construct(
        public ?string             $identifier,
        public ?string             $title,
        public array               $creators,
        public ?string             $publisher,
        public ?string             $language,
        public ?string             $rights,
        /** Publication day, at midnight in the default timezone */
        public ?\DateTimeImmutable $publication,
        /** Last modification instant, in UTC */
        public ?\DateTimeImmutable $modified,
        public ?string             $series,
        public ?string             $seriesIndex,
        public ?EpubCover          $cover,
    ) {
    }

    /**
     * Authors for the library lists: the dc:creators with the "aut" role, or, when none has it, the dc:creators
     * without a role; joined with ", ". Null when the book names no author.
     *
     * Names are deduplicated, since some files tag the same people more than once:
     * - the same name twice (letter case and spaces aside) is kept once;
     * - a name that is already a whole part of another one is dropped: "Kurone Mishima" next to
     *   "Natsume Akatsuki and Kurone Mishima". Parts are split on "and", "&" and ";" only: a comma separates
     *   "Surname, Name", and a mere substring is not enough ("Kei" stays next to "Kei Sazane").
     */
    public function getAuthors(): ?string
    {
        $creators = array_filter($this->creators, static fn (EpubCreator $creator): bool => !$creator->contributor);
        $authors = array_filter($creators, static fn (EpubCreator $creator): bool => $creator->role === 'aut');
        if ($authors === []) {
            $authors = array_filter($creators, static fn (EpubCreator $creator): bool => $creator->role === null);
        }

        $names = [];
        foreach ($authors as $author) {
            $names[self::nameKey($author->name)] ??= $author->name;
        }
        $partsOf = [];
        foreach (array_keys($names) as $key) {
            $parts = preg_split('/\s+(?:and|&)\s+|\s*[;&]\s*/iu', (string) $key) ?: [];
            $partsOf[$key] = count($parts) > 1 ? array_map(self::nameKey(...), $parts) : [];
        }
        $names = array_filter($names, static function (string $key) use ($partsOf): bool {
            foreach ($partsOf as $other => $parts) {
                if ($other !== $key && in_array($key, $parts, true)) {
                    return false;
                }
            }

            return true;
        }, ARRAY_FILTER_USE_KEY);

        return $names === [] ? null : implode(', ', $names);
    }

    private static function nameKey(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? ''));
    }
}
