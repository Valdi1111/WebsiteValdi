<?php

namespace App\BooksBundle\Service\Metadata;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Model\RanobeDbSeries;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Service\Release\ShelfReleaseUpdater;
use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\MetadataTitle;
use App\CoreBundle\Service\Metadata\MangaBakaClient;
use App\CoreBundle\Service\Metadata\MetadataMatcher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Finds the series of MangaBaka that a shelf is, only when it is certain: the one with the same entry of AniList as its
 * series on RanobeDB, else the only novel with exactly its name. Any other shelf is matched by an admin.
 */
class ShelfMatcher
{
    public function __construct(
        private readonly ShelfReleaseUpdater     $releaseUpdater,
        private readonly MangaBakaClient         $client,
        private readonly MetadataMatcher         $matcher,
        private readonly ShelfMetadataRepository $metadataRepository,
        private readonly EntityManagerInterface  $entityManager,
    ) {
    }

    /**
     * Reads the series of a shelf on RanobeDB, and saves its volumes. A shelf without one is first linked to the one with
     * its name: before anything else, because a new title would change the name it is looked for with.
     *
     * @return RanobeDbSeries|false|null null also when it may be the series of another shelf: no admin chose it, and its
     *                                   titles are not the name of this one. False when an admin gave the
     *                                   shelf another one meanwhile, which queued it again, or deleted it: nothing is saved
     *
     * @throws MetadataException when RanobeDB does not answer
     */
    public function readSeries(Shelf $shelf): RanobeDbSeries|false|null
    {
        $ranobedbId = $shelf->getRanobedbId();
        try {
            $series = $this->releaseUpdater->read($shelf);
        } catch (HttpClientException $e) {
            throw MetadataException::unavailable('RanobeDB does not answer: try again later.', $e);
        }
        if (!$this->metadataRepository->reload($shelf) || $shelf->getRanobedbId() !== $ranobedbId) {
            return false;
        }
        $this->releaseUpdater->write($shelf, $series);
        $this->entityManager->flush();

        return $series !== null && ($shelf->isRanobedbManual() || self::isCertain($shelf, $series)) ? $series : null;
    }

    /**
     * @param ?RanobeDbSeries $series what readSeries() gave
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
     * Whether one of its titles, or what comes before the subtitle, is the name of the shelf or of its folder. A shelf is
     * also linked to a series whose title only holds its name: a wrong one would rename it. "Saga, the Long Road" and
     * "Saga! The Long Road" have a subtitle too.
     */
    private static function isCertain(Shelf $shelf, RanobeDbSeries $series): bool
    {
        $names = array_diff(array_map(self::normalize(...), [(string) $shelf->getName(), $shelf->getFolderName()]), ['']);

        return array_any($series->titles, static fn (string $title): bool => array_intersect($names, [
            self::normalize($title),
            self::normalize((string) preg_split('/[:(\[,]|[!?] | - /', $title, 2)[0]),
        ]) !== []);
    }

    /**
     * Without a final "Series", as RanobeDbClient::findSeries().
     */
    private static function normalize(string $title): string
    {
        return MetadataTitle::normalize((string) preg_replace('/\s+series\s*$/i', '', $title));
    }
}
