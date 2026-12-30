<?php

namespace App\MangaBundle\Service\Relink;

use App\CoreBundle\Model\Metadata\CoverSource;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\PartMetadata;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Entity\SeriesMetadata;
use App\MangaBundle\Repository\PartMetadataRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use App\MangaBundle\Service\CoverStore;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The metadata and the stored covers of two rows that become one (Relinker, SeriesRelinker): what an admin corrected in
 * the one that goes passes to the one that stays. Where both were corrected, the one that stays counts.
 *
 * The caller flushes, and removes the row that goes only after this: its covers go with it.
 */
class RelinkedMetadata
{
    public function __construct(
        private readonly PartMetadataRepository   $partRepository,
        private readonly SeriesMetadataRepository $seriesRepository,
        private readonly CoverStore               $covers,
        private readonly EntityManagerInterface   $entityManager,
    ) {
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

    /**
     * @param bool $takeAll everything the row that goes says, and not only what was corrected
     */
    private function join(PartMetadata|SeriesMetadata $own, bool $takeAll, PartMetadata|SeriesMetadata $dropped): void
    {
        $version = $own->getCoverVersion();
        if ($takeAll) {
            $before = clone $own;
            $own->copyFrom($dropped)->adopt($before, true);
        } else {
            $own->adopt($dropped);
        }
        $this->entityManager->persist($own);
        // Not left to the foreign key: Doctrine refuses to go on with metadata whose part it has deleted
        $this->entityManager->remove($dropped);

        if ($own->getCoverVersion() !== $version) {
            $image = $this->covers->read((string) $dropped->getCoverPath());
            if ($image === null) {
                $own->setCover(CoverSource::Page);
            } else {
                $this->covers->write((string) $own->getCoverPath(), $image);
            }
            $this->covers->clean($own->getCoverFolder(), $own->getCoverVersion());
        }
    }
}
