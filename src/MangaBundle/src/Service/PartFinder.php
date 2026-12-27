<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Model\MangaFile;
use App\MangaBundle\Model\PartType;

/**
 * Looks for the parts of a series below its folder, at any depth: every .cbz and .zip file, and every folder with images
 * right inside it. Images next to other parts (a cover among the volumes) are not a part. Hidden files, __MACOSX,
 * symbolic links and any other file are left out.
 */
class PartFinder
{
    /**
     * @param string $folder the absolute folder of the series
     *
     * @return array<string, array{type: PartType, size: int, modified: int}> by path below the folder:
     *         of a folder of images, `size` is 0
     *
     * @throws \RuntimeException when a folder or a file cannot be read
     */
    public function find(string $folder): array
    {
        $found = [];
        $this->search($folder, '', $found);

        return $found;
    }

    /**
     * @param array<string, array{type: PartType, size: int, modified: int}> $found
     */
    private function search(string $root, string $path, array &$found): void
    {
        $folder = $path === '' ? $root : $root . '/' . $path;
        $before = count($found);
        $images = false;
        // hasChildren() is false for a link, and asks the disk about an entry only when the listing did not tell its type
        $entries = new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS);
        foreach ($entries as $entry) {
            $name = $entry->getFilename();
            $entryPath = $path === '' ? $name : $path . '/' . $name;
            if (MangaFile::isHidden($name)) {
                continue;
            }
            if (MangaFile::isImage($name)) {
                $images = true;
            } elseif ($entries->hasChildren()) {
                $this->search($root, $entryPath, $found);
            } elseif (MangaFile::isArchive($name) && !$entry->isLink() && $entry->isFile()) {
                $found[$entryPath] = ['type' => PartType::Archive, 'size' => $entry->getSize(), 'modified' => $entry->getMTime()];
            }
        }
        if ($images && count($found) === $before) {
            $found[$path] = ['type' => PartType::Folder, 'size' => 0, 'modified' => (int) filemtime($folder)];
        }
    }
}
