<?php

namespace App\MangaBundle\Service\Relink;

use App\CoreBundle\Service\Metadata\AbstractRelinkedMetadata;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\PartMetadata;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Entity\SeriesMetadata;
use App\MangaBundle\Repository\PartMetadataRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use App\MangaBundle\Service\CoverStore;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The metadata of two parts or two series that become one (Relinker, SeriesRelinker).
 */
class RelinkedMetadata extends AbstractRelinkedMetadata
{
    public function __construct(
        private readonly PartMetadataRepository   $partRepository,
        private readonly SeriesMetadataRepository $seriesRepository,
        CoverStore                                $covers,
        EntityManagerInterface                    $entityManager,
    ) {
        parent::__construct($covers, $entityManager);
    }

    /**
     * @param array<Part> $parts
     *
     * @return array<int, PartMetadata> by the id of the part, for the ones that have any
     */
    public function ofParts(array $parts): array
    {
        return $this->partRepository->findByParts(array_values(array_map(static fn (Part $part): int => (int) $part->getId(), $parts)));
    }

    public function isTitleLocked(Series $series): bool
    {
        return $this->seriesRepository->find($series->getId())?->isLocked('title') ?? false;
    }

    public function keepPart(Part $kept, ?PartMetadata $own, ?PartMetadata $dropped): void
    {
        if ($dropped !== null) {
            $this->join($own ?? new PartMetadata($kept), $own === null, $dropped);
        }
    }

    /**
     * Also the match with MangaBaka and the title, when the series that stays has none of its own.
     */
    public function keepSeries(Series $kept, Series $dropped): void
    {
        $own = $this->seriesRepository->find($kept->getId());
        $metadata = $this->seriesRepository->find($dropped->getId());
        if ($metadata?->isLocked('title') && !$own?->isLocked('title')) {
            $kept->setTitle($dropped->getTitle());
        }
        $isMatchTaken = $kept->getMangabakaId() === null && $dropped->getMangabakaId() !== null;
        if ($isMatchTaken) {
            $kept->setMangabakaId($dropped->getMangabakaId());
        }
        if ($metadata !== null) {
            $this->join($own ?? new SeriesMetadata($kept), $own === null || $isMatchTaken, $metadata);
        }
    }
}
