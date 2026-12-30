<?php

namespace App\BooksBundle\Service\Release;

use App\BooksBundle\Entity\Shelf;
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
 * it, and the ones that an admin added. A shelf without a main one is first linked to the one with its name, when there is
 * one.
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
     * one than before, the related ones go, also the hidden ones. Does not flush.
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
            $this->removeRelated($shelf);
        }

        return $series;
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

        $ids = array_column($related, 'id', 'id');
        foreach ($shelf->getSeries() as $row) {
            $id = $row->getRanobedbId();
            if ($row->isHidden()) {
                unset($ids[$id]);
            } elseif ($row->isManual() && $id !== $main?->id) {
                $ids[$id] = $id;
            }
        }

        $others = [];
        $hasErrors = false;
        foreach ($ids as $id) {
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
        $this->removeRelated($shelf, array_column($reading->related, 'id'));

        $position = 0;
        foreach ($reading->related as ['id' => $id, 'relation' => $relation]) {
            $series = $reading->others[$id] ?? null;
            $row = $shelf->findSeries($id) ?? ($series === null ? null : $shelf->addSeries($id));
            // One that an admin added stays theirs, below
            if ($row !== null && !$row->isManual()) {
                $row->setRelation($relation)->setPosition(++$position);
                if ($series !== null) {
                    $row->fill($series);
                }
            }
        }
        foreach ($shelf->getSeries() as $row) {
            if ($row->isManual() && !$row->isMain()) {
                $row->setPosition(++$position);
                if (isset($reading->others[$row->getRanobedbId()])) {
                    $row->fill($reading->others[$row->getRanobedbId()]);
                }
            }
        }
    }

    /**
     * The row of the old main series stays, without its relation: removeRelated() comes next.
     */
    private function writeMain(Shelf $shelf, ?RanobeDbSeries $series): void
    {
        $shelf->getMainSeries()?->setRelation(null);
        if ($series !== null) {
            $shelf->setRanobedbId($series->id);
            ($shelf->findSeries($series->id) ?? $shelf->addSeries($series->id))->fill($series)->setRelation(ShelfSeries::MAIN)->setPosition(0)->setHidden(false);
        }
    }

    /**
     * @param list<int> $except the ones that RanobeDB still relates to the main one
     */
    private function removeRelated(Shelf $shelf, array $except = []): void
    {
        foreach ($shelf->getSeries() as $row) {
            if (!$row->isMain() && !$row->isManual() && !in_array($row->getRanobedbId(), $except, true)) {
                $shelf->removeSeries($row);
            }
        }
    }

    /**
     * Whether one of its titles, or what comes before the subtitle, is the name of the shelf or of its folder. A shelf is
     * also linked to a series whose title only holds its name: a wrong one would rename it, and bring its related ones.
     * "Saga, the Long Road" and "Saga! The Long Road" have a subtitle too.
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
