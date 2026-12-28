<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Model\Ignore\IgnoreMatch;
use App\MangaBundle\Model\Ignore\IgnoreRules;
use App\MangaBundle\Model\MangaFile;
use App\MangaBundle\Model\PartType;

/**
 * Looks for the parts of a series below its folder, at any depth: every .cbz, .zip and .cbr file, and every folder with
 * images right inside it. Images next to other parts (a cover among the volumes) are not a part, also when these are
 * ignored. Hidden files, __MACOSX, symbolic links, any other file and what a .mangaignore covers are left out.
 */
class PartFinder
{
    /**
     * @param string                     $folder  the absolute folder of the series
     * @param IgnoreRules                $rules   the ones in that folder
     * @param array<string, IgnoreMatch> $ignored gets the archives and the folders that are ignored, by path. What is
     *                                            inside an ignored folder is not in it
     *
     * @return array<string, array{type: PartType, size: int, modified: int}> by path below the folder. Of a folder of
     *         images the size is the one of its images, and the time the last one among the folder and its images
     *
     * @throws \RuntimeException when a folder or a file cannot be read
     */
    public function find(string $folder, IgnoreRules $rules, array &$ignored = []): array
    {
        $found = [];
        $this->search($folder, '', $rules, $found, $ignored);

        return $found;
    }

    /**
     * @param array<string, array{type: PartType, size: int, modified: int}> $found
     * @param array<string, IgnoreMatch>                                     $ignored
     *
     * @return bool whether there is a part in the folder, also an ignored one
     */
    private function search(string $root, string $path, IgnoreRules $rules, array &$found, array &$ignored): bool
    {
        $folder = $path === '' ? $root : $root . '/' . $path;
        $hasParts = false;
        $images = $ignoredFolders = [];
        // hasChildren() is false for a link, and asks the disk about an entry only when the listing did not tell its type
        $entries = new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS);
        foreach ($entries as $entry) {
            $name = $entry->getFilename();
            $entryPath = $path === '' ? $name : $path . '/' . $name;
            if (MangaFile::isHidden($name)) {
                continue;
            }
            if (MangaFile::isImage($name)) {
                if (!$entry->isLink() && $entry->isFile()) {
                    $images[] = ['size' => $entry->getSize(), 'modified' => $entry->getMTime()];
                }
            } elseif ($entries->hasChildren()) {
                $inside = $rules->enter($name);
                if ($inside instanceof IgnoreMatch) {
                    $ignored[$entryPath] = $inside;
                    $ignoredFolders[] = $entry->getPathname();
                } else {
                    $hasParts = $this->search($root, $entryPath, $inside, $found, $ignored) || $hasParts;
                }
            } elseif (MangaFile::isArchive($name) && !$entry->isLink() && $entry->isFile()) {
                $hasParts = true;
                $match = $rules->match($name);
                if ($match === null) {
                    $found[$entryPath] = ['type' => PartType::Archive, 'size' => $entry->getSize(), 'modified' => $entry->getMTime()];
                } else {
                    $ignored[$entryPath] = $match;
                }
            }
        }
        if ($hasParts || array_any($ignoredFolders, $this->hasParts(...))) {
            return true;
        }
        if ($images === []) {
            return false;
        }
        $found[$path] = [
            'type' => PartType::Folder,
            'size' => array_sum(array_column($images, 'size')),
            // An image that is written over does not change the time of its folder
            'modified' => max((int) filemtime($folder), ...array_column($images, 'modified')),
        ];

        return true;
    }

    /**
     * Whether an ignored folder would have a part. It stops at the first one.
     */
    private function hasParts(string $folder): bool
    {
        $entries = new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS);
        foreach ($entries as $entry) {
            $name = $entry->getFilename();
            if (!MangaFile::isHidden($name) && !$entry->isLink() && ($entries->hasChildren()
                ? $this->hasParts($entry->getPathname())
                : (MangaFile::isImage($name) || MangaFile::isArchive($name)) && $entry->isFile())) {
                return true;
            }
        }

        return false;
    }
}
