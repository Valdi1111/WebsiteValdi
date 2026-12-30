<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Model\Metadata\SeriesMetadataInput;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\Api\PartMetadataInput;
use App\MangaBundle\Repository\PartMetadataRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Saves what an admin writes in the metadata. A field that changes is locked, unless the admin also says which ones are.
 */
class MetadataEditor
{
    public function __construct(
        private readonly SeriesMetadataRepository $seriesMetadataRepository,
        private readonly PartMetadataRepository   $partMetadataRepository,
        private readonly EntityManagerInterface   $entityManager,
    ) {
    }

    public function editSeries(Series $series, SeriesMetadataInput $input): void
    {
        $metadata = $this->seriesMetadataRepository->findOrNew($series)->edit(
            self::text($input->description),
            self::names($input->authors),
            self::names($input->artists),
            self::names($input->genres),
            $input->status,
            $input->year,
        );
        if ($input->locked !== null) {
            $metadata->setLockedFields($input->locked);
        }
        $this->entityManager->flush();
    }

    public function editPart(Part $part, PartMetadataInput $input): void
    {
        $metadata = $this->partMetadataRepository->findOrNew($part)->edit(self::text($input->description), self::text($input->releaseDate));
        if ($input->locked !== null) {
            $metadata->setLockedFields($input->locked);
        }
        if ($metadata->isEmpty()) {
            $this->entityManager->remove($metadata);
        }
        $this->entityManager->flush();
    }

    private static function text(?string $text): ?string
    {
        $text = trim($text ?? '');

        return $text === '' ? null : $text;
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function names(array $names): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), $names), static fn (string $name): bool => $name !== '')));
    }
}
