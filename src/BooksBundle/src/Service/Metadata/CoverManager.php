<?php

namespace App\BooksBundle\Service\Metadata;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfMetadata;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\MetadataInterface;
use App\CoreBundle\Service\Metadata\AbstractCoverManager;
use App\CoreBundle\Service\Metadata\MangaBakaClient;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Service\FilterService;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Changes the cover of a shelf. Without a choice of an admin it is the one of a book
 * (ShelfSeriesSorter::findCoverBook()).
 *
 * @extends AbstractCoverManager<Shelf>
 */
class CoverManager extends AbstractCoverManager
{
    public function __construct(
        private readonly ShelfMetadataRepository $metadataRepository,
        CoverStore                               $store,
        MangaBakaClient                          $client,
        EntityManagerInterface                   $entityManager,
        FilterService                            $filterService,
        #[Target('core.metadata_covers.cache')]
        CacheInterface                           $cache,
    ) {
        parent::__construct($store, $client, $entityManager, $filterService, $cache);
    }

    protected function find(object $owner): array
    {
        $id = $owner->getMangabakaId();
        if ($id === null) {
            return [];
        }
        $metadata = $this->metadataRepository->find($owner->getId());

        return [...self::seriesCover($metadata), ...$this->volumeCovers($id, $metadata?->getType())];
    }

    protected function metadata(object $owner): ShelfMetadata
    {
        if (!$this->metadataRepository->reload($owner)) {
            throw MetadataException::notFound('Shelf not found.');
        }

        return $this->metadataRepository->findOrNew($owner);
    }

    protected function folder(object $owner): string
    {
        return new ShelfMetadata($owner)->getCoverFolder();
    }

    protected function filters(MetadataInterface $metadata): array
    {
        return BookMetadataNormalizer::FILTERS;
    }
}
