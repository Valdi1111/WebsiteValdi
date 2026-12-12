<?php

namespace App\BooksBundle\Normalizer;

use App\BooksBundle\Entity\BookMetadata;
use InvalidArgumentException;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

class BookMetadataNormalizer implements NormalizerInterface
{
    const string FILTER_TYPE = 'filter_type';
    const string FILTER_THUMB = 'books_thumb';
    const string FILTER_COVER = 'books_cover';

    public function __construct(
        #[Autowire(service: 'serializer.normalizer.object')]
        private readonly NormalizerInterface $normalizer,
        private readonly CacheManager        $cacheManager)
    {
    }

    /**
     * @inheritDoc
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        if (!$data instanceof BookMetadata) {
            throw new InvalidArgumentException(sprintf("The object must be an instance of '%s'.", BookMetadata::class));
        }
        $json = $this->normalizer->normalize($data, $format, $context);
        if (isset($context[self::FILTER_TYPE])) {
            $json['cover_url'] = $data->hasCover() ? $this->coverUrl($data, $context[self::FILTER_TYPE]) : null;
        }
        return $json;
    }

    /**
     * Thumbnail URL of the cover. The cache is keyed by book id, so the cover version is appended: a cover that
     * changed gets a new URL and the browser does not show its cached copy of the old one.
     */
    private function coverUrl(BookMetadata $metadata, string $filter): string
    {
        $url = $this->cacheManager->getBrowserPath((string) $metadata->getBookId(), $filter);
        if ($metadata->getCoverVersion() === null) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . 'v=' . rawurlencode($metadata->getCoverVersion());
    }

    /**
     * @inheritDoc
     */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof BookMetadata;
    }

    /**
     * @inheritDoc
     */
    public function getSupportedTypes(?string $format): array
    {
        return [
            BookMetadata::class => true,
        ];
    }
}
