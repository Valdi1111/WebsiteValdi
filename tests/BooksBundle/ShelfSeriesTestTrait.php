<?php

namespace App\Tests\BooksBundle;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfSeries;
use App\BooksBundle\Model\RanobeDbSeries;

/**
 * The series of a shelf as RanobeDB gives them.
 */
trait ShelfSeriesTestTrait
{
    /**
     * @param array<string, ?int> $volumes the date of the English release of each volume, by its title, in order
     */
    private static function ranobeDb(int $id, string $title, array $volumes = [], ?string $status = null): RanobeDbSeries
    {
        return new RanobeDbSeries($id, $title, $title, [$title], null, array_map(static fn (int $index, string $volume, ?int $date): array => [
            'title' => $volume, 'latin' => null, 'place' => $index + 1, 'date' => $date,
        ], array_keys(array_keys($volumes)), array_keys($volumes), $volumes), $status);
    }

    /**
     * @param array<string, ?int> $volumes  as in ranobeDb()
     * @param ?string             $relation null: an admin chose it for the sub-folder with its title
     */
    private static function addSeries(Shelf $shelf, int $id, string $title, array $volumes = [], ?string $relation = ShelfSeries::MAIN): ShelfSeries
    {
        if ($relation === ShelfSeries::MAIN) {
            $shelf->setRanobedbId($id);
        } elseif ($relation === null) {
            $shelf->findOrNewPart($title)->setRanobedbId($id);
        }

        return $shelf->addSeries($id)->fill(self::ranobeDb($id, $title, $volumes))->setRelation($relation);
    }

    /**
     * @return list<array{int, ?string, list<string>}> the id, the relation and the titles of the volumes of each one
     */
    private static function seriesOf(Shelf $shelf): array
    {
        return array_map(static fn (ShelfSeries $series): array => [$series->getRanobedbId(), $series->getRelation(), array_column($series->getVolumes(), 'title')], $shelf->getSeries());
    }
}
