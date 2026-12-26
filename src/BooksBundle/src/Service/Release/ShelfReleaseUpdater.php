<?php

namespace App\BooksBundle\Service\Release;

use App\BooksBundle\Entity\Shelf;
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
     * @return bool false when the shelf has no series: none has its name, or RanobeDB does not have the one it is
     *              linked to. Its volumes are emptied then
     *
     * @throws ExceptionInterface when RanobeDB does not answer; the shelf keeps the volumes it had
     */
    public function update(Shelf $shelf): bool
    {
        $series = $shelf->getRanobedbId() ?? $this->client->findSeries((string) $shelf->getName());
        $releases = $series === null ? null : $this->client->getVolumes($series);
        $shelf->setReleases($releases);
        if ($releases === null) {
            return false;
        }
        $shelf->setRanobedbId($series);

        return true;
    }
}
