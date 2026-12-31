<?php

namespace App\CoreBundle\Model\Metadata;

use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The part of the query string of a list that filters it by the metadata of its series (SeriesMetadataTrait). A series
 * without metadata matches none of them.
 */
final readonly class MetadataFilter
{
    public function __construct(
        /** One or more, separated by commas: a series must have all of them */
        #[Assert\Length(max: 255)]
        public ?string         $genre = null,

        #[Assert\Length(max: 255)]
        public ?string         $author = null,

        /** `status` is the reading status in the list of the books */
        public ?MetadataStatus $seriesStatus = null,

        public ?ContentRating  $contentRating = null,

        /** In English */
        public ?bool           $licensed = null,
    ) {
    }

    /**
     * @return list<string>
     */
    private function genres(): array
    {
        return preg_split('/\s*,\s*/', trim($this->genre ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    public function isEmpty(): bool
    {
        return $this->genres() === [] && [$this->author, $this->seriesStatus, $this->contentRating, $this->licensed] === [null, null, null, null];
    }

    /**
     * @param string $alias of the metadata in the query
     */
    public function apply(QueryBuilder $qb, string $alias): void
    {
        foreach ($this->genres() as $i => $genre) {
            $qb->andWhere("$alias.genres LIKE :genre$i")->setParameter("genre$i", self::has($genre));
        }
        if ($this->author !== null) {
            $qb->andWhere("$alias.authors LIKE :author")->setParameter('author', self::has($this->author));
        }
        foreach (['status' => 'seriesStatus', 'contentRating' => 'contentRating', 'licensed' => 'licensed'] as $field => $name) {
            if ($this->$name !== null) {
                $qb->andWhere("$alias.$field = :$name")->setParameter($name, $this->$name);
            }
        }
    }

    /**
     * The LIKE pattern for a JSON list of names that has this one. MySQL compares the text of a JSON column byte by byte.
     */
    public static function has(string $name): string
    {
        return '%' . self::escape(self::encode($name)) . '%';
    }

    /**
     * The LIKE pattern for a JSON list with this text in one of its names: between two quotes, so that a bracket is not the
     * one of the list.
     */
    public static function contains(string $text): string
    {
        return '%"%' . self::escape(substr(self::encode($text), 1, -1)) . '%"%';
    }

    /**
     * As MySQL writes it: with the quotes around it, and only quotes, backslashes and control characters escaped.
     */
    private static function encode(string $text): string
    {
        return json_encode($text, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function escape(string $text): string
    {
        return addcslashes($text, '%_\\');
    }

    /**
     * The values that the series of a list have, to choose from.
     *
     * @param list<array{genres: list<string>, authors: list<string>, status: ?MetadataStatus, contentRating: ?ContentRating, licensed: ?bool, type: ?string}> $rows
     *
     * @return array{genres: list<string>, authors: list<string>, statuses: list<string>, content_ratings: list<string>, licensed: list<bool>, types: list<string>}
     */
    public static function values(array $rows): array
    {
        $distinct = static fn (array $values): array => array_values(array_unique(array_filter($values, static fn (mixed $value): bool => $value !== null)));

        return [
            'genres' => $distinct(array_merge(...array_column($rows, 'genres'))),
            'authors' => $distinct(array_merge(...array_column($rows, 'authors'))),
            'statuses' => $distinct(array_map(static fn (array $row): ?string => $row['status']?->value, $rows)),
            'content_ratings' => $distinct(array_map(static fn (array $row): ?string => $row['contentRating']?->value, $rows)),
            'licensed' => $distinct(array_column($rows, 'licensed')),
            'types' => $distinct(array_column($rows, 'type')),
        ];
    }
}
