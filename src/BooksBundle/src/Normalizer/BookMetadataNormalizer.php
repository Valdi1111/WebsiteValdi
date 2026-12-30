<?php

namespace App\BooksBundle\Normalizer;

use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Service\BookCoverUrlGenerator;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

class BookMetadataNormalizer implements NormalizerInterface
{
    const string FILTER_TYPE = 'filter_type';
    const string FILTER_THUMB = 'books_thumb';
    const string FILTER_COVER = 'books_cover';
    /**
     * The small one first, as CoverWarmup makes them. Also to remove the thumbnails of a book: without them the ones of
     * the manga with the same id would go too
     */
    const array FILTERS = [self::FILTER_THUMB, self::FILTER_COVER];

    public function __construct(
        #[Autowire(service: 'serializer.normalizer.object')]
        private readonly NormalizerInterface   $normalizer,
        private readonly BookCoverUrlGenerator $coverUrlGenerator)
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
            $json['cover_url'] = $data->hasCover() ? $this->coverUrlGenerator->url($data->getBookId(), $data->getCoverVersion(), $context[self::FILTER_TYPE]) : null;
        }
        return $json;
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
