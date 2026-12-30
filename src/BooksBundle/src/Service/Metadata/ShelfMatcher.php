<?php

namespace App\BooksBundle\Service\Metadata;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Model\RanobeDbSeries;
use App\BooksBundle\Model\ShelfReading;
use App\BooksBundle\Service\Release\ShelfReleaseUpdater;
use App\BooksBundle\Service\Release\ShelfSeriesSorter;
use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\MetadataSeries;
use App\CoreBundle\Service\Metadata\MangaBakaClient;
use App\CoreBundle\Service\Metadata\MetadataMatcher;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Finds the series of MangaBaka that a shelf is, only when it is certain: the one with the same entry of AniList as its
 * series on RanobeDB, else the only novel with exactly its name. Any other shelf is matched by an admin.
 *
 * Its sub-folders are looked for among the novels that MangaBaka relates to that one.
 */
class ShelfMatcher
{
    /** One request each, a second apart */
    private const int MAX_RELATED = 15;

    public function __construct(
        private readonly ShelfReleaseUpdater $releaseUpdater,
        private readonly MangaBakaClient     $client,
        private readonly MetadataMatcher     $matcher,
    ) {
    }

    /**
     * Reads the series of a shelf on RanobeDB, and saves them (ShelfReleaseUpdater::refresh()). A shelf without one is first
     * linked to the one with its name: before anything else, because a new title would change the name it is looked for with.
     *
     * @return ShelfReading|false false when an admin changed or deleted the shelf meanwhile: nothing is saved
     *
     * @throws MetadataException when RanobeDB does not answer
     */
    public function readSeries(Shelf $shelf): ShelfReading|false
    {
        try {
            return $this->releaseUpdater->refresh($shelf);
        } catch (HttpClientException $e) {
            throw MetadataException::unavailable('RanobeDB does not answer: try again later.', $e);
        }
    }

    /**
     * @param ?RanobeDbSeries $series the main series of the shelf, when it is certain (ShelfReading::certain())
     *
     * @return int|null its id on MangaBaka, null when it is not certain
     *
     * @throws HttpClientException
     * @throws \UnexpectedValueException
     */
    public function find(Shelf $shelf, ?RanobeDbSeries $series): ?int
    {
        $found = $series?->anilistId === null ? [] : $this->client->findByAnilist($series->anilistId);
        if (count($found) === 1) {
            return $found[0];
        }

        return $this->matcher->find([(string) $shelf->getName(), $shelf->getFolderName()], static fn (?string $type): bool => $type === MangaBakaClient::NOVEL, true);
    }

    /**
     * What MangaBaka says of the sub-folders of a shelf. One that is matched is read again. Any other one is matched when its
     * books belong to a single series of the saga, unless an admin removed its match.
     *
     * @param array<string, list<Book>> $folders the books of each sub-folder, by its name
     *
     * @return array<string, array{int, MetadataSeries}> the id that was asked and the answer, by the name of the folder
     *
     * @throws HttpClientException
     * @throws \UnexpectedValueException
     * @throws MetadataException when MangaBaka does not have the series of one of them any more
     */
    public function findParts(Shelf $shelf, array $folders): array
    {
        $unmatched = array_filter($folders, static function (string $folder) use ($shelf): bool {
            $part = $shelf->findPart($folder);

            return $part === null || ($part->getMangabakaId() === null && !$part->isMatchManual());
        }, ARRAY_FILTER_USE_KEY);
        $saga = $unmatched === [] || $shelf->getMangabakaId() === null ? [] : $this->readSaga($shelf->getMangabakaId());
        $titles = array_map(static fn (MetadataSeries $series): array => $series->titles, $saga);

        $found = [];
        foreach ($folders as $folder => $books) {
            $id = isset($unmatched[$folder]) ? ShelfSeriesSorter::findOfFolder($shelf, $books, $titles) : $shelf->findPart($folder)?->getMangabakaId();
            if ($id !== null) {
                $series = $saga[$id] ?? $this->client->getSeries($id);
                $found[$folder] = [$id, $series ?? throw MetadataException::invalid(sprintf('MangaBaka does not have the series of the folder “%s”.', $folder))];
            }
        }

        return $found;
    }

    /**
     * A series with the novels that MangaBaka relates to it, from one to the next.
     *
     * @return array<int, MetadataSeries> by id
     */
    private function readSaga(int $mangabakaId): array
    {
        $saga = [];
        $ids = [$mangabakaId];
        // The list grows while it is read
        for ($i = 0; $i < min(count($ids), self::MAX_RELATED); ++$i) {
            $series = $this->client->getSeries($ids[$i]);
            if ($series?->type === MangaBakaClient::NOVEL) {
                $saga[$series->id] = $series;
                $ids = array_values(array_unique([...$ids, ...$series->related]));
            }
        }

        return $saga;
    }
}
