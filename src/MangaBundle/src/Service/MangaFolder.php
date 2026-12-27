<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\Pages\ArchivePages;
use App\MangaBundle\Model\Pages\FolderPages;
use App\MangaBundle\Model\Pages\PartPages;
use App\MangaBundle\Model\PartType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The folder of the manga (MANGA_BASE_FOLDER), with one folder per series. Nothing in it is ever written here.
 */
readonly class MangaFolder
{
    public function __construct(
        #[Autowire(param: 'manga.base_folder')]
        private ?string $folder,
    ) {
    }

    public function isConfigured(): bool
    {
        return trim((string) $this->folder) !== '';
    }

    /**
     * The folder as it is configured, for the file manager, which checks that it is there.
     *
     * @throws MangaException when it is not configured
     */
    public function getPath(): string
    {
        return $this->isConfigured() ? (string) $this->folder : throw MangaException::notConfigured();
    }

    /**
     * The real path of the folder.
     *
     * @throws MangaException when it is not configured, or not there
     */
    public function getRoot(): string
    {
        $root = realpath($this->getPath());
        if ($root === false || !is_dir($root)) {
            throw MangaException::unavailable();
        }

        return $root;
    }

    /**
     * The pages of a part, as they are on the disk now.
     *
     * @throws MangaException
     */
    public function openPart(Part $part): PartPages
    {
        $root = $this->getRoot();
        $path = realpath(rtrim($root . '/' . $part->getSeries()->getPath() . '/' . $part->getPath(), '/'));
        // A folder may have become a link to another place since the scan
        if ($path === false || !str_starts_with($path, $root . '/')) {
            throw MangaException::notFound(sprintf('%s is no longer in the manga folder: it was moved, renamed or deleted.', $part->getLabel()));
        }

        return $part->getType() === PartType::Folder ? FolderPages::read($path) : ArchivePages::read($path);
    }
}
