<?php

namespace App\MangaBundle\Service\Items;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\Ignore\IgnoreFile;
use App\MangaBundle\Model\Ignore\IgnoreRules;
use App\MangaBundle\Model\ItemSelection;
use App\MangaBundle\Model\MangaFile;
use App\MangaBundle\Model\Pages\ArchivePages;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\PartFinder;

/**
 * Whether the series and the parts that an admin chose are on the disk as the last scan left them. That a path is there
 * does not say it: a folder of images is no part any more once an archive comes in it, and what it holds is another one.
 */
class ItemDisk
{
    public function __construct(
        private readonly MangaFolder    $folder,
        private readonly PartFinder     $finder,
        private readonly PartRepository $partRepository,
    ) {
    }

    /**
     * The real path of the folder of a library.
     *
     * @throws MangaException when it is not there, or is empty: its disk may not be mounted, and all would seem gone
     */
    public function open(Library $library): string
    {
        clearstatcache(true);
        if ($this->folder->listSeries($library) === []) {
            throw MangaException::unavailable();
        }

        return $this->folder->getRoot($library);
    }

    /**
     * Only for what the last scan found there: of a missing part nothing is on the disk, whatever is at its path.
     */
    public function isThere(string $root, Series|Part $item): bool
    {
        $path = $root . '/' . ItemSelection::pathOf($item);

        return $item->isPresent() && (file_exists($path) || is_link($path));
    }

    /**
     * Whether a series is still a folder, and a part still the archive or the folder of images it was.
     *
     * @throws MangaException when it cannot be read
     */
    public function isTheSame(string $root, Series|Part $item): bool
    {
        $path = ItemSelection::pathOf($item);
        if (!MangaFolder::contains($root, $path)) {
            return false;
        }
        if ($item instanceof Part && $item->getType() === PartType::Archive) {
            return is_file($root . '/' . $path);
        }
        if (!is_dir($root . '/' . $path)) {
            return false;
        }

        // The rules above do not matter: an ignored archive next to the images counts too
        return $item instanceof Series || isset($this->find($root, $path, IgnoreRules::of($root . '/' . $path))['']);
    }

    /**
     * Whether the folder of a series holds a part that the last scan did not find: no confirmation has counted it.
     *
     * @throws MangaException when it cannot be read
     */
    public function hasNewParts(string $root, Series $series): bool
    {
        $rules = IgnoreRules::at($root, $series->getPath());
        if ($rules === null) {
            // Ignored since the scan, which would not look inside
            return true;
        }
        $known = [];
        foreach ($this->partRepository->findBy(['series' => $series]) as $part) {
            $known[$part->getPath()] = $part->isPresent();
        }
        foreach ($this->find($root, $series->getPath(), $rules) as $path => $file) {
            if (!($known[$path] ?? false) && ($file['type'] === PartType::Folder || ArchivePages::isPart($root . '/' . $series->getPath() . '/' . $path))) {
                return true;
            }
        }

        return false;
    }

    /**
     * How many files and folders of a series are not in one of its parts. A folder without parts counts as one, with all
     * it holds. The .mangaignore are left out.
     *
     * @throws MangaException when a folder cannot be read
     */
    public function countOthers(string $root, Series $series): int
    {
        $types = $folders = [];
        foreach ($this->partRepository->findBy(['series' => $series]) as $part) {
            if ($part->getState() !== DiskState::Missing) {
                $types[$part->getPath()] = $part->getType();
                for ($folder = $part->getPath(); $folder !== '' && $folder !== '.'; $folder = dirname($folder)) {
                    $folders[$folder] = true;
                }
            }
        }
        try {
            return self::count($root . '/' . $series->getPath(), '', $types, $folders);
        } catch (\UnexpectedValueException $e) {
            throw self::unreadable($series->getPath(), $e);
        }
    }

    /**
     * @param array<string, PartType> $types   of the parts, by path
     * @param array<string, true>     $folders the paths of the parts, and of the folders they are in
     */
    private static function count(string $root, string $path, array $types, array $folders): int
    {
        $count = 0;
        $isPart = ($types[$path] ?? null) === PartType::Folder;
        foreach (new \FilesystemIterator(rtrim($root . '/' . $path, '/')) as $entry) {
            $name = $entry->getFilename();
            $entryPath = ltrim($path . '/' . $name, '/');
            if ($name === IgnoreFile::NAME || ($isPart && MangaFile::isImage($name) && !MangaFile::isHidden($name))) {
                continue;
            }
            if (!isset($folders[$entryPath])) {
                ++$count;
            } elseif (!$entry->isLink() && $entry->isDir()) {
                $count += self::count($root, $entryPath, $types, $folders);
            }
        }

        return $count;
    }

    /**
     * @return array<string, array{type: PartType, size: int, modified: int}> the parts of a folder, "" for itself
     *
     * @throws MangaException
     */
    private function find(string $root, string $path, IgnoreRules $rules): array
    {
        try {
            return $this->finder->find($root . '/' . $path, $rules);
        } catch (\RuntimeException $e) {
            throw $e instanceof MangaException ? $e : self::unreadable($path, $e);
        }
    }

    private static function unreadable(string $path, \Throwable $previous): MangaException
    {
        return MangaException::unreadable(sprintf('A folder or a file of "%s" cannot be read.', $path), $previous);
    }
}
