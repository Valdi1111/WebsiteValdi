<?php

namespace App\MangaBundle\Model\Api;

use App\MangaBundle\Model\SeriesListFilter;
use App\MangaBundle\Model\SeriesListSort;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /api/libraries/{library}/series: one page of the list, searched and sorted on the server.
 */
readonly class SeriesListQuery
{
    public function __construct(
        #[Assert\Range(min: 1, max: 100)]
        public int               $limit = 20,

        #[Assert\PositiveOrZero]
        public int               $offset = 0,

        /** Words searched in the title, the authors and the name of the folder; each one must be in one of them */
        #[Assert\Length(max: 255)]
        public ?string           $q = null,

        public SeriesListSort    $sort = SeriesListSort::Recent,

        /** `asc` or `desc`; the natural direction of the sort when missing */
        #[Assert\Choice(choices: ['asc', 'desc'])]
        public ?string           $order = null,

        public ?SeriesListFilter $filter = null,

        /** Only the series of this translation group */
        #[Assert\Length(max: 255)]
        public ?string           $group = null,

        /** "manga", "manhwa"..., as SeriesMetadata::getType() */
        #[Assert\Length(max: 20)]
        public ?string           $type = null,
    ) {
    }

    /**
     * The words of the search, at most 8 (the rest is ignored)
     *
     * @return list<string>
     */
    public function terms(): array
    {
        $words = preg_split('/\s+/u', trim($this->q ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_slice($words, 0, 8);
    }

    public function direction(): \SortDirection
    {
        return match ($this->order) {
            'asc' => \SortDirection::Ascending,
            'desc' => \SortDirection::Descending,
            default => $this->sort->defaultDirection(),
        };
    }
}
