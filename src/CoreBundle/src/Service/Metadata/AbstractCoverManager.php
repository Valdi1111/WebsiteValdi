<?php

namespace App\CoreBundle\Service\Metadata;

use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Exception\UserFacingHttpExceptionInterface;
use App\CoreBundle\Model\Metadata\CoverAddress;
use App\CoreBundle\Model\Metadata\CoverImage;
use App\CoreBundle\Model\Metadata\CoverSource;
use App\CoreBundle\Model\Metadata\MetadataInterface;
use App\CoreBundle\Model\Metadata\SeriesMetadataInterface;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Service\FilterService;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Changes the cover of a series, or of a part of one.
 *
 * An admin can choose one of the covers of MangaBaka, or send an image: `cover` is then locked. An image is always
 * downloaded, never shown from the site it comes from.
 *
 * @template TOwner of object the entity of the site that has the cover
 */
abstract class AbstractCoverManager
{
    /** The id of the cover of the whole series in all(): it is not one of the images MangaBaka gives an id */
    private const int SERIES_COVER = 0;
    /** The language of the first edition, by the type of the series: the English one often has no cover yet */
    private const array LANGUAGES = ['manga' => 'ja', 'manhwa' => 'ko', 'manhua' => 'zh', 'novel' => 'ja'];
    /** Pixels, for the page where one is chosen */
    private const int PREVIEW_WIDTH = 240;

    /**
     * @param CacheInterface $cache core.metadata_covers.cache
     */
    public function __construct(
        protected readonly CoverStore             $store,
        private readonly MangaBakaClient          $client,
        protected readonly EntityManagerInterface $entityManager,
        private readonly FilterService            $filterService,
        private readonly CacheInterface           $cache,
    ) {
    }

    /**
     * The covers to choose from, the best ones first: seriesCover() and volumeCovers().
     *
     * @param TOwner $owner
     *
     * @return list<array{id: int, image: string, label: string}> empty for a series that is not matched
     *
     * @throws HttpClientException
     * @throws \UnexpectedValueException
     */
    abstract protected function find(object $owner): array;

    /**
     * The row to change, as it is in the database now: the image took some time.
     *
     * @param TOwner $owner
     *
     * @throws UserFacingHttpExceptionInterface when the owner was deleted meanwhile
     */
    abstract protected function metadata(object $owner): MetadataInterface;

    /**
     * MetadataInterface::getCoverFolder(), also of an owner without a row.
     *
     * @param TOwner $owner
     */
    abstract protected function folder(object $owner): string;

    /**
     * @return list<string> the filters of LiipImagine to make at once for a cover that is stored
     */
    abstract protected function filters(MetadataInterface $metadata): array;

    /**
     * The covers MangaBaka has for an owner.
     *
     * @param TOwner $owner
     *
     * @return list<array{id: int, url: string, label: string}> empty for a series that is not matched
     *
     * @throws HttpClientException
     * @throws \UnexpectedValueException
     */
    public function all(object $owner): array
    {
        return array_map(static fn (array $cover): array => [
            'id' => $cover['id'],
            'url' => CoverAddress::url($cover['image'], self::PREVIEW_WIDTH),
            'label' => $cover['label'],
        ], $this->find($owner));
    }

    /**
     * @param TOwner $owner
     * @param int    $cover its id in all()
     *
     * @throws HttpClientException
     * @throws \UnexpectedValueException
     */
    public function choose(object $owner, int $cover): void
    {
        $image = array_find($this->find($owner), static fn (array $item): bool => $item['id'] === $cover)['image']
            ?? throw MetadataException::invalid('MangaBaka does not have this cover any more.');
        $content = $this->download($owner, $image);
        $this->save($this->metadata($owner)->lock('cover'), CoverSource::Provider, CoverStore::version($image), $content);
    }

    /**
     * @param TOwner $owner
     *
     * @throws MetadataException when it is not an image that can be a cover
     */
    public function upload(object $owner, string $content): void
    {
        $image = CoverImage::make($content);
        $this->save($this->metadata($owner)->lock('cover'), CoverSource::Upload, CoverStore::version($content), $image);
    }

    /**
     * Back to the automatic cover.
     *
     * @param TOwner $owner
     */
    public function reset(object $owner): void
    {
        $this->clear($this->metadata($owner)->unlock('cover'));
    }

    /**
     * Downloads a cover of MangaBaka, before any row is read again to be changed.
     *
     * @param TOwner $owner
     *
     * @return string|null null when it is stored already: an address always gives the same image
     *
     * @throws HttpClientException
     * @throws MetadataException   when it is not an image that can be a cover
     */
    public function download(object $owner, string $image): ?string
    {
        return $this->store->has($this->folder($owner) . '/' . CoverStore::version($image)) ? null : CoverImage::make($this->client->download($image));
    }

    /**
     * @param ?string $image null when it is already stored
     */
    protected function save(MetadataInterface $metadata, CoverSource $source, string $version, ?string $image): void
    {
        $path = $metadata->getCoverFolder() . '/' . $version;
        if ($image !== null) {
            $this->store->write($path, $image);
        }
        $metadata->setCover($source, $version);
        $this->entityManager->flush();
        $this->store->clean($metadata->getCoverFolder(), $version);

        foreach ($this->filters($metadata) as $filter) {
            try {
                $this->filterService->warmUpCache($path, $filter);
            } catch (\Exception) {
                // The first page that shows it makes it
            }
        }
    }

    protected function clear(MetadataInterface $metadata): void
    {
        $metadata->setCover(CoverSource::Page);
        $this->entityManager->flush();
        $this->store->clean($metadata->getCoverFolder());
    }

    /**
     * @return list<array{id: int, image: string, label: string}> the cover of the whole series, if there is one
     */
    protected static function seriesCover(?SeriesMetadataInterface $metadata): array
    {
        $image = $metadata?->getProviderCover();

        return $image === null ? [] : [['id' => self::SERIES_COVER, 'image' => $image, 'label' => 'Cover of the series']];
    }

    /**
     * The covers of the volumes, the English ones first, then by number.
     *
     * @param ?string $type the one of the series on MangaBaka
     *
     * @return list<array{id: int, image: string, label: string, number: ?float}>
     *
     * @throws HttpClientException
     * @throws \UnexpectedValueException
     */
    protected function volumeCovers(int $mangabakaId, ?string $type): array
    {
        $languages = array_values(array_filter(['en', self::LANGUAGES[$type] ?? null]));
        $covers = $this->cache->get($mangabakaId . '.' . implode('.', $languages), fn (): array => $this->client->getCovers($mangabakaId, $languages));
        // The order of MangaBaka stays among the others, which is by number
        usort($covers, static fn (array $a, array $b): int => ($a['language'] !== 'en') <=> ($b['language'] !== 'en'));

        return array_map(static fn (array $cover): array => [
            'id' => $cover['id'],
            'image' => $cover['image'],
            'label' => trim('Volume ' . $cover['index']) . ($cover['language'] === 'en' ? '' : ' (' . \Locale::getDisplayLanguage($cover['language'], 'en') . ')'),
            'number' => $cover['number'],
        ], $covers);
    }
}
