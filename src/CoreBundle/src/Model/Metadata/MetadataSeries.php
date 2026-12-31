<?php

namespace App\CoreBundle\Model\Metadata;

/**
 * What MangaBaka says of a series.
 */
final readonly class MetadataSeries
{
    private const string URL = 'https://mangabaka.org/';
    private const int MAX_TITLE = 255;
    /** Pixels, for the results of a search */
    private const int SEARCH_COVER_WIDTH = 180;
    /** What MangaBaka calls the other series of a saga. Not "adaptation": the manga, or the anime */
    private const array SAGA = ['sequel', 'prequel', 'side_story', 'spin_off'];

    /**
     * @param list<string> $titles  every title, also the main one
     * @param list<string> $authors
     * @param list<string> $artists
     * @param list<string> $genres
     * @param ?bool        $licensed in English
     * @param ?float       $rating  from 0 to 100
     * @param ?string      $cover   CoverAddress::read()
     * @param ?int         $malId   its entry on MyAnimeList
     * @param ?int         $anilistId
     * @param list<int>    $related the ids of the other series of its saga
     */
    public function __construct(
        public int             $id,
        public string          $title,
        public array           $titles = [],
        public ?string         $nativeTitle = null,
        public ?string         $type = null,
        public ?MetadataStatus $status = null,
        public ?int            $year = null,
        public ?int            $totalChapters = null,
        public ?int            $totalVolumes = null,
        public ?ContentRating  $contentRating = null,
        public ?bool           $licensed = null,
        public ?float          $rating = null,
        public array           $authors = [],
        public array           $artists = [],
        public array           $genres = [],
        public ?string         $description = null,
        public ?string         $cover = null,
        public ?int            $malId = null,
        public ?int            $anilistId = null,
        public array           $related = [],
    ) {
    }

    /**
     * The page of a series on MangaBaka.
     */
    public static function url(int $id): string
    {
        return self::URL . $id;
    }

    /**
     * @param array<string, mixed> $row a series of an answer. `title`, `year` and `genres` are deprecated: they are used
     *                                  only when what replaces them says nothing
     *
     * @throws \UnexpectedValueException when it is not a series
     */
    public static function read(array $row): self
    {
        $id = $row['id'] ?? null;
        $titles = [];
        foreach (is_array($row['titles'] ?? null) ? $row['titles'] : [] as $title) {
            if (is_string($title['title'] ?? null)) {
                $titles[] = ['title' => $title['title'], 'language' => $title['language'] ?? '', 'native' => in_array('native', $title['traits'] ?? [], true), 'primary' => $title['is_primary'] ?? false];
            }
        }
        $title = $row['title'] ?? $titles[0]['title'] ?? null;
        if (!is_int($id) || !is_string($title) || !is_string($row['type'] ?? null)) {
            throw new \UnexpectedValueException('MangaBaka answered in a shape that is not known.');
        }

        $main = array_find($titles, static fn (array $item): bool => $item['primary'] && $item['language'] === 'en');
        // The ones in Latin letters are the same title as it is pronounced
        $native = array_find($titles, static fn (array $item): bool => $item['native'] && $item['primary'] && !str_ends_with($item['language'], '-Latn'));
        $start = $row['published']['start_date'] ?? null;
        $status = MetadataStatus::tryFrom((string) ($row['status'] ?? ''));

        return new self(
            id: $id,
            title: mb_substr($main['title'] ?? $title, 0, self::MAX_TITLE),
            titles: array_values(array_unique([$title, ...array_column($titles, 'title')])),
            nativeTitle: $native['title'] ?? null,
            type: $row['type'],
            status: $status === MetadataStatus::Unknown ? null : $status,
            year: self::number(is_string($start) ? substr($start, 0, 4) : $row['year'] ?? null),
            totalChapters: self::number($row['total_chapters'] ?? null),
            // Only when the series is over
            totalVolumes: self::number($row['final_volume'] ?? null),
            contentRating: ContentRating::tryFrom((string) ($row['content_rating'] ?? '')),
            licensed: is_bool($row['is_licensed'] ?? null) ? $row['is_licensed'] : null,
            rating: is_numeric($row['rating'] ?? null) ? round((float) $row['rating'], 1) : null,
            authors: self::names($row['authors'] ?? null),
            artists: self::names($row['artists'] ?? null),
            genres: self::genres($row),
            description: MetadataText::plain(is_string($row['description'] ?? null) ? $row['description'] : null),
            cover: CoverAddress::read($row['cover'] ?? null),
            malId: self::number($row['source']['my_anime_list']['id'] ?? null),
            anilistId: self::number($row['source']['anilist']['id'] ?? null),
            related: self::related($row['relationships'] ?? null),
        );
    }

    /**
     * As a result of the search of an admin who matches a series.
     *
     * @return array<string, mixed>
     */
    public function toSearchResult(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'native_title' => $this->nativeTitle,
            'type' => $this->type,
            'status' => $this->status,
            'year' => $this->year,
            'total_volumes' => $this->totalVolumes,
            'total_chapters' => $this->totalChapters,
            'authors' => $this->authors,
            'description' => $this->description,
            'cover_url' => $this->cover === null ? null : CoverAddress::url($this->cover, self::SEARCH_COVER_WIDTH),
            'url' => self::url($this->id),
        ];
    }

    /**
     * The numbers come as texts, "12.5" too.
     */
    private static function number(mixed $value): ?int
    {
        return is_numeric($value) && $value > 0 ? (int) $value : null;
    }

    /**
     * @return list<string>
     */
    private static function names(mixed $names): array
    {
        return is_array($names) ? array_values(array_unique(array_filter($names, static fn (mixed $name): bool => is_string($name) && $name !== ''))) : [];
    }

    /**
     * @return list<int>
     */
    private static function related(mixed $relationships): array
    {
        $ids = [];
        foreach (self::SAGA as $relation) {
            array_push($ids, ...array_filter((array) ($relationships[$relation] ?? []), is_int(...)));
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<string> "Slice of Life", without the ones that say how the story goes; or the deprecated ones,
     *                      "slice_of_life"
     */
    private static function genres(array $row): array
    {
        $tags = is_array($row['tags_v2'] ?? null) ? $row['tags_v2'] : [];
        $genres = self::names(array_column(array_filter($tags, static fn (mixed $tag): bool => is_array($tag) && ($tag['is_genre'] ?? false) && !($tag['is_spoiler'] ?? false)), 'name'));

        return $genres !== [] ? $genres : self::names($row['genres'] ?? null);
    }
}
