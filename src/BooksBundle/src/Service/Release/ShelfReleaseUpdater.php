<?php

namespace App\BooksBundle\Service\Release;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfPart;
use App\BooksBundle\Entity\ShelfSeries;
use App\BooksBundle\Model\RanobeDbSeries;
use App\BooksBundle\Model\ShelfReading;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\CoreBundle\Model\Metadata\MetadataTitle;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Writes into a shelf what RanobeDB says of its series (Shelf::getSeries()): the main one, the ones that RanobeDB relates to
 * it, and the ones that an admin chose for its sub-folders. A shelf without a main one is first linked to the one with its
 * name, when there is one.
 */
class ShelfReleaseUpdater
{
    public function __construct(
        private readonly RanobeDbClient          $client,
        private readonly ShelfMetadataRepository $metadataRepository,
        private readonly EntityManagerInterface  $entityManager,
    ) {
    }

    /**
     * Only the main series, for a request that cannot wait for the others: the worker reads them later. When it is another
     * one than before, the related ones go. Does not flush.
     *
     * @return RanobeDbSeries|null as ShelfReading::$main
     *
     * @throws ExceptionInterface when RanobeDB does not answer; the shelf keeps what it had
     */
    public function update(Shelf $shelf): ?RanobeDbSeries
    {
        $series = $this->readMain($shelf);
        $isAnother = $series?->id !== $shelf->getMainSeries()?->getRanobedbId();
        $this->writeMain($shelf, $series);
        if ($isAnother) {
            self::writeOthers($shelf);
        }

        return $series;
    }

    /**
     * Gives a sub-folder of the shelf the series that an admin chose for it, which is read at once, or with null the one that
     * the titles of its books say. Does not flush.
     *
     * @return bool false when RanobeDB does not have it: nothing changes
     *
     * @throws ExceptionInterface when RanobeDB does not answer: nothing changes
     */
    public function choose(Shelf $shelf, string $folder, ?int $ranobedbId): bool
    {
        $series = $ranobedbId === null ? null : $this->client->getSeries($ranobedbId);
        if ($series === null && $ranobedbId !== null) {
            return false;
        }
        $shelf->findOrNewPart($folder)->setRanobedbId($ranobedbId);
        $relations = [];
        foreach ($shelf->getSeries() as $row) {
            if (!$row->isMain() && $row->getRelation() !== null) {
                $relations[$row->getRanobedbId()] = $row->getRelation();
            }
        }
        self::writeOthers($shelf, $relations, $series === null ? [] : [$series->id => $series]);

        return true;
    }

    /**
     * Every series of the shelf, one request each. Nothing changes while it waits for RanobeDB. The shelf is then read again,
     * so what an admin changed meanwhile stays.
     *
     * @return ShelfReading|false false when an admin gave the shelf another main series meanwhile, which queued it again, or
     *                            deleted it: nothing is saved
     *
     * @throws ExceptionInterface when RanobeDB cannot be reached, or does not answer for the main series; the shelf keeps
     *                            what it had
     */
    public function refresh(Shelf $shelf): ShelfReading|false
    {
        $ranobedbId = $shelf->getRanobedbId();
        $reading = $this->read($shelf);
        if (!$this->metadataRepository->reload($shelf) || $shelf->getRanobedbId() !== $ranobedbId) {
            return false;
        }
        $this->write($shelf, $reading);
        $this->entityManager->flush();

        return $reading;
    }

    private function readMain(Shelf $shelf): ?RanobeDbSeries
    {
        $id = $shelf->getRanobedbId() ?? $this->client->findSeries((string) $shelf->getName());

        return $id === null ? null : $this->client->getSeries($id);
    }

    private function read(Shelf $shelf): ShelfReading
    {
        $main = $this->readMain($shelf);
        $isCertain = $main !== null && ($shelf->isRanobedbManual() || self::isCertain($shelf, $main));
        $related = $isCertain ? array_values(array_filter($main->related, static fn (array $other): bool => $other['id'] !== $main->id)) : [];

        $others = [];
        $hasErrors = false;
        foreach (array_diff(array_unique([...array_column($related, 'id'), ...self::chosen($shelf)]), [$main?->id]) as $id) {
            try {
                $others[$id] = $this->client->getSeries($id);
            } catch (TransportExceptionInterface $e) {
                throw $e;
            } catch (ExceptionInterface) {
                $hasErrors = true;
            }
        }

        return new ShelfReading($main, $isCertain, $related, array_filter($others), $hasErrors);
    }

    private function write(Shelf $shelf, ShelfReading $reading): void
    {
        $this->writeMain($shelf, $reading->main);
        self::writeOthers($shelf, array_column($reading->related, 'relation', 'id'), $reading->others);
    }

    /**
     * The row of the old main series stays, without its relation: writeOthers() comes next.
     */
    private function writeMain(Shelf $shelf, ?RanobeDbSeries $series): void
    {
        $shelf->getMainSeries()?->setRelation(null);
        if ($series !== null) {
            $shelf->setRanobedbId($series->id);
            ($shelf->findSeries($series->id) ?? $shelf->addSeries($series->id))->fill($series)->setRelation(ShelfSeries::MAIN)->setPosition(0);
            if ($series->status !== null) {
                $this->metadataRepository->findOrNew($shelf)->takeStatus();
            }
        }
    }

    /**
     * The series after the main one: the ones that RanobeDB relates to it, then the ones that an admin chose for the
     * sub-folders. Any other one goes.
     *
     * @param array<int, string>         $relations the relation of the first ones, by id
     * @param array<int, RanobeDbSeries> $read      the ones that were read now, by id. One without a row waits for it
     */
    private static function writeOthers(Shelf $shelf, array $relations = [], array $read = []): void
    {
        $ids = array_unique([...array_keys($relations), ...self::chosen($shelf)]);
        foreach ($shelf->getSeries() as $row) {
            if (!$row->isMain() && !in_array($row->getRanobedbId(), $ids, true)) {
                $shelf->removeSeries($row);
            }
        }
        $position = 0;
        foreach ($ids as $id) {
            $row = $shelf->findSeries($id) ?? (isset($read[$id]) ? $shelf->addSeries($id) : null);
            if ($row !== null && !$row->isMain()) {
                $row->setRelation($relations[$id] ?? null)->setPosition(++$position);
                if (isset($read[$id])) {
                    $row->fill($read[$id]);
                }
            }
        }
    }

    /**
     * @return list<int> the ids of the series that an admin chose for the sub-folders
     */
    private static function chosen(Shelf $shelf): array
    {
        return array_values(array_filter(array_map(static fn (ShelfPart $part): ?int => $part->getRanobedbId(), $shelf->getParts())));
    }

    /**
     * Whether one of its titles, or what comes before the subtitle, is the name of the shelf or of its folder. A shelf is
     * also linked to a series whose title only holds its name: a wrong one would rename it, and bring its related ones.
     */
    private static function isCertain(Shelf $shelf, RanobeDbSeries $series): bool
    {
        $names = array_diff(array_map(self::normalize(...), [(string) $shelf->getName(), $shelf->getFolderName()]), ['']);

        return array_any($series->titles, static fn (string $title): bool => array_intersect($names, [
            self::normalize($title),
            self::normalize(RanobeDbClient::withoutSubtitle($title)),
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
