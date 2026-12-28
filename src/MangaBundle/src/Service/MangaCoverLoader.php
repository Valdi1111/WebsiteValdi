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
 * LiipImagine binary loader of the covers. The "path" it receives is the id of a part, whose first page is the cover, or
 * the path of a cover in CoverStore ("series/5/{version}").
 */
#[AutoconfigureTag('liip_imagine.binary.loader', attributes: ['loader' => 'manga.cover_loader'])]
class MangaCoverLoader implements LoaderInterface
{
    private const int MAX_BYTES = 64 * 1024 * 1024;
    /** The largest cover (manga_cover) */
    private const int WIDTH = 600;
    private const int HEIGHT = 900;
    private const int QUALITY = 92;

    public function __construct(
        private readonly PartRepository $partRepository,
        private readonly MangaFolder    $folder,
        private readonly CoverStore     $covers,
    ) {
    }

    public function find($path): BinaryInterface
    {
        $path = (string) $path;
        if (!ctype_digit($path)) {
            // A JPEG (CoverImage)
            $content = $this->covers->read($path) ?? throw new NotLoadableException(sprintf('Cover not resolvable, "%s" not found', $path));

            return new Binary(self::shrink($content), 'image/jpeg', 'jpg');
        }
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

        return $format === 'jpg' ? new Binary(self::shrink($content), $type, $format) : new Binary($content, $type, $format);
    }

    /**
     * The top of the image, as large as the largest cover. LiipImagine would decode all of it: a JPEG can be decoded at a
     * smaller size, which takes less than half the time.
     */
    private static function shrink(string $content): string
    {
        [$width, $height] = @getimagesizefromstring($content) ?: [0, 0];
        if ($width <= self::WIDTH) {
            return $content;
        }
        $height = max(1, (int) round($height * self::WIDTH / $width));
        try {
            $image = new \Imagick();
            $image->setOption('jpeg:size', self::WIDTH . 'x' . $height);
            $image->readImageBlob($content);
            $image->resizeImage(self::WIDTH, $height, \Imagick::FILTER_TRIANGLE, 1);
            $image->cropImage(self::WIDTH, min($height, self::HEIGHT), 0, 0);
            $image->setImagePage(0, 0, 0, 0);
            $image->setImageCompressionQuality(self::QUALITY);

            return $image->getImageBlob();
        } catch (\ImagickException) {
            return $content;
        }
    }
}
