<?php

namespace App\MangaBundle\Service\Items;

use App\CoreBundle\Exception\LibraryConflictException;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\ItemSelection;
use App\MangaBundle\Model\MangaFile;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\ProgressRepository;
use App\MangaBundle\Service\Ignore\IgnoreEditor;
use App\MangaBundle\Service\MangaScanner;
use App\MangaBundle\Service\RowRemover;
use App\MangaBundle\Service\ScanProgress;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * "Delete" of the admins, for series and parts: their rows, the progress of every user, and their files when asked.
 *
 * The disk changes only for what the last scan found there, and only while it is still the same (ItemDisk). What is
 * missing loses its row and nothing else.
 */
class ItemRemover
{
    private readonly Filesystem $filesystem;

    public function __construct(
        private readonly ItemDisk               $disk,
        private readonly IgnoreEditor           $ignoreEditor,
        private readonly RowRemover             $rowRemover,
        private readonly MangaScanner           $scanner,
        private readonly ScanProgress           $scanProgress,
        private readonly PartRepository         $partRepository,
        private readonly ProgressRepository     $progressRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
        $this->filesystem = new Filesystem();
    }

    /**
     * What the confirmation says.
     *
     * @return array{series: int, parts: int, missing: int, size: int, users: int, other_files: int} `parts` with the ones
     *         of the series, also the ignored ones; `missing` of them; `size` in bytes on the disk; `users` with a
     *         progress there; `other_files` in the folders of the series (ItemDisk::countOthers())
     *
     * @throws MangaException when a series is to be there, and its library is not, or cannot be read
     */
    public function describe(ItemSelection $items): array
    {
        $series = array_map(static fn (Series $item): int => (int) $item->getId(), $items->series);
        $parts = array_map(static fn (Part $item): int => (int) $item->getId(), $items->parts);
        $others = 0;
        if (array_any($items->series, static fn (Series $item): bool => $item->isPresent())) {
            $root = $this->disk->open($items->library);
            foreach ($items->series as $item) {
                $others += $this->disk->isThere($root, $item) && $this->disk->isTheSame($root, $item) ? $this->disk->countOthers($root, $item) : 0;
            }
        }

        return [
            'series' => count($series),
            ...$this->partRepository->measure($series, $parts),
            'users' => $this->progressRepository->countUsers($series, $parts),
            'other_files' => $others,
        ];
    }

    /**
     * Without the files, what is still on the disk gets a line in a .mangaignore: the next scan would add it again.
     *
     * @param bool $files deletes them for good, and the folders of the series with all they hold
     *
     * @return array{series: int, parts: int} how many were removed
     *
     * @throws LibraryConflictException while a scan of the library is waiting or running
     * @throws MangaException           for what changed on the disk since the last scan, or cannot be deleted: it keeps its
     *                                  rows, and the others are removed; or when a .mangaignore cannot be written, and
     *                                  nothing is removed then
     */
    public function remove(ItemSelection $items, bool $files): array
    {
        $this->scanProgress->assertNoScan($items->library);
        $root = $this->disk->open($items->library);

        $changed = $failed = $ignored = [];
        foreach ([...$items->series, ...$items->parts] as $item) {
            if (!$this->disk->isThere($root, $item)) {
                continue;
            }
            try {
                if (!$this->disk->isTheSame($root, $item) || ($files && $item instanceof Series && $this->disk->hasNewParts($root, $item))) {
                    $changed[] = $item;
                } elseif (!$files) {
                    $ignored[] = ItemSelection::pathOf($item);
                } elseif (!($item instanceof Series ? $this->deleteSeries($root, $item) : $this->deletePart($root, $item))) {
                    $failed[] = $item;
                }
            } catch (MangaException) {
                // It cannot be read. The others may be deleted already
                $failed[] = $item;
            }
        }
        $this->ignoreEditor->ignore($items->library, $ignored);

        $isRemoved = static fn (Series|Part $item): bool => !in_array($item, $changed, true) && !in_array($item, $failed, true);
        $series = array_values(array_filter($items->series, $isRemoved));
        $parts = array_values(array_filter($items->parts, $isRemoved));
        array_walk($series, fn (Series $item) => $this->rowRemover->removeSeries($item));
        $this->rowRemover->removeParts($parts);
        $this->entityManager->flush();
        // What changed waits for the scan that the message asks for: a confirmation must not count less than what goes
        $folderOf = static fn (Series|Part $item): string => explode('/', ItemSelection::pathOf($item))[0];
        $this->scanner->refresh($items->library, array_values(array_diff($items->folders(), array_map($folderOf, [...$series, ...$changed]))));

        $problems = array_filter([
            $changed === [] ? null : ItemSelection::names($changed) . ' changed on the disk since the last scan: scan the library first.',
            $failed === [] ? null : 'The site could not delete ' . ItemSelection::names($failed) . ' from the disk, or not all of it. What is left stays in the library.',
        ]);
        if ($problems !== []) {
            throw MangaException::unreadable(implode(' ', $problems));
        }

        return ['series' => count($series), 'parts' => count($parts)];
    }

    private function deleteSeries(string $root, Series $series): bool
    {
        // Or what is inside would go before the folder is refused
        if (!is_writable($root)) {
            return false;
        }
        try {
            $this->filesystem->remove($root . '/' . $series->getPath());
        } catch (IOException) {
            return false;
        }

        return true;
    }

    /**
     * Deletes the archive, or the images of the folder. The folder goes when nothing else is in it, and so do the ones
     * above it that are left empty: rmdir() refuses a folder that holds something.
     *
     * @return bool false when it is still there
     */
    private function deletePart(string $root, Part $part): bool
    {
        $path = ItemSelection::pathOf($part);
        if ($part->getType() === PartType::Archive) {
            if (!@unlink($root . '/' . $path)) {
                return false;
            }
            $path = dirname($path);
        } elseif (!self::deleteImages($root . '/' . $path)) {
            return false;
        } elseif (!str_contains($path, '/')) {
            // The folder of the series: it was the part
            @rmdir($root . '/' . $path);
        }
        while (str_contains($path, '/') && @rmdir($root . '/' . $path)) {
            $path = dirname($path);
        }

        return true;
    }

    /**
     * The images right inside a folder, as PartFinder counts them.
     */
    private static function deleteImages(string $folder): bool
    {
        // Or none, or all of them
        if (!is_writable($folder)) {
            return false;
        }
        try {
            // The list first: it is not read while its files go
            foreach (iterator_to_array(new \FilesystemIterator($folder), false) as $file) {
                $name = $file->getFilename();
                if (MangaFile::isImage($name) && !MangaFile::isHidden($name) && !$file->isLink() && $file->isFile() && !@unlink($file->getPathname())) {
                    return false;
                }
            }
        } catch (\RuntimeException) {
            return false;
        }

        return true;
    }
}
