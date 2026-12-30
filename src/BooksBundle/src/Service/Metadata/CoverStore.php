<?php

namespace App\BooksBundle\Service\Metadata;

use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\CoreBundle\Service\Metadata\CoverStore as BaseCoverStore;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The covers of the shelves ("shelves/5/{version}") that are not the one of a book. They are in the share folder, which a
 * deploy does not touch.
 */
class CoverStore extends BaseCoverStore
{
    public function __construct(#[Autowire('%kernel.share_dir%/books-covers')] string $folder, CacheManager $cacheManager)
    {
        parent::__construct($folder, BookMetadataNormalizer::FILTERS, $cacheManager);
    }
}
