<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\Pages\ArchivePages;
use App\MangaBundle\Model\Pages\FolderPages;
use App\MangaBundle\Model\Pages\PartPages;
use App\MangaBundle\Model\PartType;

/**
 * The folder of a library, with one folder per series. Nothing in it is ever written here.
 */
readonly class MangaFolder
{
    /**
     * The real path of the folder.
     *
     * @throws MangaException when it is not there
     */
    public function getRoot(Library $library): string
    {
        $root = realpath($library->getBasePath());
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
        $series = $part->getSeries();
        $root = $this->getRoot($series->getLibrary() ?? throw MangaException::notFound('It is in no library.'));
        $path = realpath(rtrim($root . '/' . $series->getPath() . '/' . $part->getPath(), '/'));
        // A folder may have become a link to another place since the scan
        if ($path === false || !str_starts_with($path, $root . '/')) {
            throw MangaException::notFound(sprintf('%s is no longer in the library: it was moved, renamed or deleted.', $part->getLabel()));
        }

        return $part->getType() === PartType::Folder ? FolderPages::read($path) : ArchivePages::read($path);
    }
}
