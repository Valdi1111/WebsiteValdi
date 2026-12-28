<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\PartName;
use App\MangaBundle\Model\PartOrder;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\SeriesRepository;

/**
 * Gives the parts that are there the setting "a name with only a number" (PlainNumber) after it changed: the ones whose
 * name does not say what they are, unless an admin did. The caller flushes.
 */
class PlainNumberUpdater
{
    public function __construct(
        private readonly SeriesRepository $seriesRepository,
        private readonly PartRepository   $partRepository,
    ) {
    }

    public function updateLibrary(Library $library): void
    {
        foreach ($this->seriesRepository->findBy(['library' => $library, 'plainNumber' => null]) as $series) {
            $this->updateSeries($series);
        }
    }

    public function updateSeries(Series $series): void
    {
        $parts = $this->partRepository->findBy(['series' => $series]);
        foreach ($parts as $part) {
            if (!$part->isLocked('kind') && PartName::of($part)->kind === null) {
                $part->setKind($series->resolvePlainNumber()->kind($part->getPath()));
            }
        }
        PartOrder::apply($parts);
    }
}
