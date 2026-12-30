<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\CoverAddress;
use App\CoreBundle\Model\Metadata\CoverImage;
use App\CoreBundle\Model\Metadata\CoverSource;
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
 * Changes the cover of a series or of a part.
 *
 * Without a choice of an admin, a series has the cover of MangaBaka, or its first page when there is none, and a part its
 * first page. An admin can choose one of the covers of MangaBaka, or send an image: `cover` is then locked. An image is
 * always downloaded, never shown from the site it comes from.
 */
class CoverManager
{
    /** The id of the cover of the whole series in all(): it is not one of the images MangaBaka gives an id */
    private const int SERIES_COVER = 0;
    /** The language of the first edition, by the type of the series: the English one often has no cover yet */
    private const array LANGUAGES = ['manga' => 'ja', 'manhwa' => 'ko', 'manhua' => 'zh'];
    /** Pixels, for the page where one is chosen */
    private const int PREVIEW_WIDTH = 240;

    public function __construct(
        private readonly SeriesMetadataRepository $seriesMetadataRepository,
        private readonly PartMetadataRepository   $partMetadataRepository,
        private readonly CoverStore               $store,
        private readonly MangaBakaClient          $client,
        private readonly EntityManagerInterface   $entityManager,
        private readonly FilterService            $filterService,
        #[Target('core.metadata_covers.cache')]
        private readonly CacheInterface           $cache,
    ) {
    }

    /**
     * The covers MangaBaka has for a series, or for the series of a part: the ones of the same volume come first.
     *
     * @return list<array{id: int, url: string, label: string}> empty for a series that is not matched
     *
     * @throws HttpClientException
     * @throws \UnexpectedValueException
     */
    public function all(Series|Part $owner): array
    {
        return array_map(static fn (array $cover): array => [
            'id' => $cover['id'],
            'url' => CoverAddress::url($cover['image'], self::PREVIEW_WIDTH),
            'label' => $cover['label'],
        ], $this->find($owner));
    }

    /**
     * @param int $cover its id in all()
     *
     * @throws HttpClientException
     * @throws \UnexpectedValueException
     */
    public function choose(Series|Part $owner, int $cover): void
    {
        $image = array_find($this->find($owner), static fn (array $item): bool => $item['id'] === $cover)['image']
            ?? throw MetadataException::invalid('MangaBaka does not have this cover any more.');
        $content = $this->download($owner, $image);
        $this->save($this->metadata($owner)->lock('cover'), CoverSource::Provider, CoverStore::version($image), $content);
    }

    /**
     * @throws MetadataException when it is not an image that can be a cover
     */
    public function upload(Series|Part $owner, string $content): void
    {
        $image = CoverImage::make($content);
        $this->save($this->metadata($owner)->lock('cover'), CoverSource::Upload, CoverStore::version($content), $image);
    }

    /**
     * Back to the automatic cover. A series whose cover cannot be downloaded now has its first page until the next
     * refresh.
     */
    public function reset(Series|Part $owner): void
    {
        $image = $owner instanceof Series ? $this->seriesMetadataRepository->find($owner->getId())?->getProviderCover() : null;
        try {
            $content = $image === null ? null : $this->download($owner, $image);
        } catch (HttpClientException|MetadataException) {
            $image = null;
        }
        $metadata = $this->metadata($owner)->unlock('cover');
        $image === null ? $this->clear($metadata) : $this->save($metadata, CoverSource::Provider, CoverStore::version($image), $content);
    }

    /**
     * Downloads a cover of MangaBaka, before any row is read again to be changed.
     *
     * @return string|null null when it is stored already: an address always gives the same image
     *
     * @throws HttpClientException
     * @throws MetadataException   when it is not an image that can be a cover
     */
    public function download(Series|Part $owner, string $image): ?string
    {
        $folder = ($owner instanceof Series ? new SeriesMetadata($owner) : new PartMetadata($owner))->getCoverFolder();

        return $this->store->has($folder . '/' . CoverStore::version($image)) ? null : CoverImage::make($this->client->download($image));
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

    /**
     * The row to change, as it is in the database now: the image took some time.
     */
    private function metadata(Series|Part $owner): SeriesMetadata|PartMetadata
    {
        if (!$this->seriesMetadataRepository->reload($owner instanceof Series ? $owner : $owner->getSeries())) {
            throw MangaException::notFound('Series not found.');
        }

        return $owner instanceof Series ? $this->seriesMetadataRepository->findOrNew($owner) : $this->partMetadataRepository->findOrNew($owner);
    }

    /**
     * @param ?string $image null when it is already stored
     */
    private function save(SeriesMetadata|PartMetadata $metadata, CoverSource $source, string $version, ?string $image): void
    {
        $path = $metadata->getCoverFolder() . '/' . $version;
        if ($image !== null) {
            $this->store->write($path, $image);
        }
        $metadata->setCover($source, $version);
        $this->entityManager->flush();
        $this->store->clean($metadata->getCoverFolder(), $version);

        foreach ($metadata instanceof SeriesMetadata ? CoverUrlGenerator::FILTERS : [CoverUrlGenerator::FILTER_THUMB] as $filter) {
            try {
                $this->filterService->warmUpCache($path, $filter);
            } catch (\Exception) {
                // The first page that shows it makes it
            }
        }
    }

    private function clear(SeriesMetadata|PartMetadata $metadata): void
    {
        $metadata->setCover(CoverSource::Page);
        if ($metadata instanceof PartMetadata && $metadata->isEmpty()) {
            $this->entityManager->remove($metadata);
        }
        $this->entityManager->flush();
        $this->store->clean($metadata->getCoverFolder());
    }

    /**
     * @return list<array{id: int, image: string, label: string}>
     */
    private function find(Series|Part $owner): array
    {
        $series = $owner instanceof Series ? $owner : $owner->getSeries();
        $id = $series->getMangabakaId();
        if ($id === null) {
            return [];
        }
        $metadata = $this->seriesMetadataRepository->find($series->getId());
        $languages = array_values(array_filter(['en', self::LANGUAGES[$metadata?->getType()] ?? null]));
        $covers = $this->cache->get($id . '.' . implode('.', $languages), fn (): array => $this->client->getCovers($id, $languages));

        $number = $owner instanceof Part && $owner->getKind() === PartKind::Volume ? $owner->getNumber() : null;
        // The order of MangaBaka stays among the others, which is by number
        usort($covers, static fn (array $a, array $b): int => [$number === null || $a['number'] !== $number, $a['language'] !== 'en'] <=> [$number === null || $b['number'] !== $number, $b['language'] !== 'en']);
        $covers = array_map(static fn (array $cover): array => [
            'id' => $cover['id'],
            'image' => $cover['image'],
            'label' => trim('Volume ' . $cover['index']) . ($cover['language'] === 'en' ? '' : ' (' . \Locale::getDisplayLanguage($cover['language'], 'en') . ')'),
        ], $covers);
        $image = $metadata?->getProviderCover();
        $own = $image === null ? [] : [['id' => self::SERIES_COVER, 'image' => $image, 'label' => 'Cover of the series']];

        return $owner instanceof Series ? [...$own, ...$covers] : [...$covers, ...$own];
    }
}
