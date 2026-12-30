<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Model\Metadata\SeriesMetadataInput;
use App\CoreBundle\Service\Metadata\SeriesMetadataEditor;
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
        SeriesMetadataEditor::edit($this->seriesMetadataRepository->findOrNew($series), $input);
        $this->entityManager->flush();
    }

    public function editPart(Part $part, PartMetadataInput $input): void
    {
        $metadata = $this->partMetadataRepository->findOrNew($part)->edit(SeriesMetadataEditor::text($input->description), SeriesMetadataEditor::text($input->releaseDate));
        if ($input->locked !== null) {
            $metadata->setLockedFields($input->locked);
        }
        if ($metadata->isEmpty()) {
            $this->entityManager->remove($metadata);
        }
        $this->entityManager->flush();
    }
}
