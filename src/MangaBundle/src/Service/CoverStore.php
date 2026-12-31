<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Service\Metadata\CoverStore as BaseCoverStore;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The covers of the series ("series/5/{version}") and of the parts ("parts/12/{version}") that are not a first page. They
 * are in the share folder, which a deploy does not touch.
 */
class CoverStore extends BaseCoverStore
{
    public function __construct(#[Autowire('%kernel.share_dir%/manga-covers')] string $folder, CacheManager $cacheManager)
    {
        parent::__construct($folder, CoverUrlGenerator::FILTERS, $cacheManager);
    }
}
