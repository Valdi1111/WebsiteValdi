<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\CoverSource;
use App\CoreBundle\Model\Metadata\MetadataInterface;
use App\CoreBundle\Service\Metadata\AbstractCoverManager;
use App\CoreBundle\Service\Metadata\MangaBakaClient;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\PartMetadata;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Entity\SeriesMetadata;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Repository\PartMetadataRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Service\FilterService;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Changes the cover of a series or of a part. Without a choice of an admin, a series has the cover of MangaBaka, or its
 * first page when there is none, and a part its first page.
 *
 * @extends AbstractCoverManager<Series|Part>
 */
class CoverManager extends AbstractCoverManager
{
    public function __construct(
        private readonly SeriesMetadataRepository $seriesMetadataRepository,
        private readonly PartMetadataRepository   $partMetadataRepository,
        CoverStore                                $store,
        MangaBakaClient                           $client,
        EntityManagerInterface                    $entityManager,
        FilterService                             $filterService,
        #[Target('core.metadata_covers.cache')]
        CacheInterface                            $cache,
    ) {
        parent::__construct($store, $client, $entityManager, $filterService, $cache);
    }

    /**
     * A series whose cover cannot be downloaded now has its first page until the next refresh.
     */
    public function reset(object $owner): void
    {
        $image = $owner instanceof Series ? $this->seriesMetadataRepository->find($owner->getId())?->getProviderCover() : null;
        try {
            $content = $image === null ? null : $this->download($owner, $image);
        } catch (HttpClientException|MetadataException) {
            $image = null;
        }
        if ($image === null) {
            parent::reset($owner);
        } else {
            $this->save($this->metadata($owner)->unlock('cover'), CoverSource::Provider, CoverStore::version($image), $content);
        }
    }

    /**
     * Gives a series the cover it has on MangaBaka, unless its cover is locked.
     *
     * @param ?string $content what download() gave. Without it a cover that is not stored cannot change
     */
    public function follow(SeriesMetadata $metadata, ?string $content): void
    {
        if ($metadata->isLocked('cover')) {
            return;
        }
        $image = $metadata->getProviderCover();
        if ($image === null) {
            $this->clear($metadata);
        } elseif ($content !== null || $this->store->has($metadata->getCoverFolder() . '/' . CoverStore::version($image))) {
            $this->save($metadata, CoverSource::Provider, CoverStore::version($image), $content);
        }
    }

    protected function metadata(object $owner): SeriesMetadata|PartMetadata
    {
        if (!$this->seriesMetadataRepository->reload($owner instanceof Series ? $owner : $owner->getSeries())) {
            throw MangaException::notFound('Series not found.');
        }

        return $owner instanceof Series ? $this->seriesMetadataRepository->findOrNew($owner) : $this->partMetadataRepository->findOrNew($owner);
    }

    protected function folder(object $owner): string
    {
        return ($owner instanceof Series ? new SeriesMetadata($owner) : new PartMetadata($owner))->getCoverFolder();
    }

    protected function filters(MetadataInterface $metadata): array
    {
        return $metadata instanceof SeriesMetadata ? CoverUrlGenerator::FILTERS : [CoverUrlGenerator::FILTER_THUMB];
    }

    protected function clear(MetadataInterface $metadata): void
    {
        if ($metadata instanceof PartMetadata && $metadata->setCover(CoverSource::Page)->isEmpty()) {
            $this->entityManager->remove($metadata);
        }
        parent::clear($metadata);
    }

    /**
     * For a part, the ones of the same volume come first, and the one of the series last.
     */
    protected function find(object $owner): array
    {
        $series = $owner instanceof Series ? $owner : $owner->getSeries();
        $id = $series->getMangabakaId();
        if ($id === null) {
            return [];
        }
        $metadata = $this->seriesMetadataRepository->find($series->getId());
        $covers = $this->volumeCovers($id, $metadata?->getType());
        if ($owner instanceof Series) {
            return [...self::seriesCover($metadata), ...$covers];
        }
        $number = $owner->getKind() === PartKind::Volume ? $owner->getNumber() : null;
        if ($number !== null) {
            usort($covers, static fn (array $a, array $b): int => ($a['number'] !== $number) <=> ($b['number'] !== $number));
        }

        return [...$covers, ...self::seriesCover($metadata)];
    }
}
