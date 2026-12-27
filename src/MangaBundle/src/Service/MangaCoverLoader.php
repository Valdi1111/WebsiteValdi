<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\PageType;
use App\MangaBundle\Repository\PartRepository;
use Liip\ImagineBundle\Binary\BinaryInterface;
use Liip\ImagineBundle\Binary\Loader\LoaderInterface;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Model\Binary;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * LiipImagine binary loader of the covers: the "path" it receives is the id of a part, whose first page is the cover.
 */
#[AutoconfigureTag('liip_imagine.binary.loader', attributes: ['loader' => 'manga.cover_loader'])]
class MangaCoverLoader implements LoaderInterface
{
    private const int MAX_BYTES = 64 * 1024 * 1024;

    public function __construct(
        private readonly PartRepository $partRepository,
        private readonly MangaFolder    $folder,
    ) {
    }

    public function find($path): BinaryInterface
    {
        $part = $this->partRepository->find((int) $path);
        if ($part === null) {
            throw new NotLoadableException(sprintf('Cover not resolvable, part "%s" not found', $path));
        }
        try {
            $pages = $this->folder->openPart($part);
            if ($pages->count() === 0 || $pages->getPageSize(1) > self::MAX_BYTES) {
                throw new NotLoadableException(sprintf('Cover not resolvable, part "%s" has no first page, or a too large one', $path));
            }
            $content = (string) stream_get_contents($pages->open(1), self::MAX_BYTES);
        } catch (MangaException $e) {
            throw new NotLoadableException(sprintf('Cover not resolvable for part "%s": %s', $path, $e->getMessage()), 0, $e);
        }
        [$type, $format] = PageType::detect($content) ?? throw new NotLoadableException(sprintf('The first page of part "%s" is not an image', $path));

        return new Binary($content, $type, $format);
    }
}
