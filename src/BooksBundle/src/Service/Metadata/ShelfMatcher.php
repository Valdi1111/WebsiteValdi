<?php

namespace App\BooksBundle\Service\Metadata;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Model\RanobeDbSeries;
use App\BooksBundle\Model\ShelfReading;
use App\BooksBundle\Service\Release\ShelfReleaseUpdater;
use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Service\Metadata\MangaBakaClient;
use App\CoreBundle\Service\Metadata\MetadataMatcher;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Finds the series of MangaBaka that a shelf is, only when it is certain: the one with the same entry of AniList as its
 * series on RanobeDB, else the only novel with exactly its name. Any other shelf is matched by an admin.
 */
class ShelfMatcher
{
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
}
