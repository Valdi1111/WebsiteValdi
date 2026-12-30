<?php

namespace App\BooksBundle\Service\Release;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Model\RanobeDbSeries;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Writes into a shelf the volumes of its series that are out in English, or have a date (Shelf::getReleases()). A shelf
 * without a series is first linked to the one with its name, when there is one.
 */
class ShelfReleaseUpdater
{
    public function __construct(private readonly RanobeDbClient $client)
    {
    }

    /**
     * Does not flush.
     *
     * @return RanobeDbSeries|null null when the shelf has no series: none has its name, or RanobeDB does not have the one
     *                             it is linked to. Its volumes are emptied then
     *
     * @throws ExceptionInterface when RanobeDB does not answer; the shelf keeps the volumes it had
     */
    public function update(Shelf $shelf): ?RanobeDbSeries
    {
        $series = $this->read($shelf);
        $this->write($shelf, $series);

        return $series;
    }

    /**
     * The first half of update(), which waits for RanobeDB and changes nothing: for who reads the shelf again before
     * write().
     *
     * @throws ExceptionInterface when RanobeDB does not answer
     */
    public function read(Shelf $shelf): ?RanobeDbSeries
    {
        $id = $shelf->getRanobedbId() ?? $this->client->findSeries((string) $shelf->getName());

        return $id === null ? null : $this->client->getSeries($id);
    }

    public function write(Shelf $shelf, ?RanobeDbSeries $series): void
    {
        $shelf->setReleases($series?->volumes);
        if ($series !== null) {
            $shelf->setRanobedbId($series->id);
        }
    }
}
