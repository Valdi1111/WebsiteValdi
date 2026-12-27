<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\MangaFile;
use App\MangaBundle\Model\NaturalOrder;
use App\MangaBundle\Model\Pages\ArchivePages;
use App\MangaBundle\Model\Pages\FolderPages;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\PartName;
use App\MangaBundle\Model\PartOrder;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\SeriesRepository;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;

/**
 * Brings the series and the parts of the database in line with the manga folder, one series after the other, and tells
 * its progress (ScanProgress).
 *
 * A file or a folder that did not change since the last scan is not opened again. What an admin corrected stays: the
 * title, the kind and the number come from the names once, when a series or a part is found for the first time.
 *
 * @phpstan-import-type Scan from ScanProgress
 */
class MangaScanner
{
    public function __construct(
        private readonly MangaFolder            $folder,
        private readonly PartFinder             $finder,
        private readonly SeriesRepository       $seriesRepository,
        private readonly PartRepository         $partRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly CacheManager           $cacheManager,
        private readonly ScanProgress           $progress,
    ) {
    }

    /**
     * @return Scan
     */
    public function scan(): array
    {
        $scan = $this->progress->start();
        // The worker that scans lives longer than a scan
        clearstatcache(true);
        $missing = [];
        foreach ($this->seriesRepository->findBy(['missing' => false]) as $series) {
            $missing[$series->getPath()] = $series->getId();
        }

        try {
            $root = $this->folder->getRoot();
            $names = $this->listSeries($root);
            // What the mount point of a disk that is not mounted looks like
            if ($names === [] && $missing !== []) {
                throw MangaException::unavailable();
            }
        } catch (MangaException $e) {
            return $this->progress->save(['status' => 'failed', 'error' => $e->getMessage()] + $scan);
        }

        $scan['total'] = count($names);
        foreach ($names as $name) {
            $this->entityManager->clear();
            unset($missing[$name]);
            try {
                if (mb_check_encoding($name, 'UTF-8')) {
                    $this->scanSeries($root . '/' . $name, $name, $scan);
                } else {
                    $scan['errors'][] = self::error(mb_scrub($name), null, 'The name of the folder is not valid UTF-8.');
                }
            } catch (\RuntimeException) {
                // Nothing can be said of its parts: they stay as they are
                $scan['errors'][] = self::error($name, null, 'A folder or a file of the series cannot be read.');
            }
            ++$scan['processed'];
            $this->progress->save($scan);
        }

        foreach ($missing as $id) {
            $series = $this->seriesRepository->find($id)?->setMissing(true);
            foreach ($series === null ? [] : $this->partRepository->findBySeries($series) as $part) {
                $part->setMissing(true);
                ++$scan['missing'];
            }
        }
        $this->entityManager->flush();

        return $this->progress->save(['status' => 'completed'] + $scan);
    }

    /**
     * @return list<string> the names of the folders of the series
     */
    private function listSeries(string $root): array
    {
        $names = [];
        try {
            $entries = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
            foreach ($entries as $entry) {
                if (!MangaFile::isHidden($entry->getFilename()) && $entries->hasChildren()) {
                    $names[] = $entry->getFilename();
                }
            }
        } catch (\UnexpectedValueException) {
            throw MangaException::unavailable();
        }

        return NaturalOrder::sort($names, static fn (string $name): string => $name);
    }

    /**
     * @param Scan $scan
     */
    private function scanSeries(string $folder, string $name, array &$scan): void
    {
        $series = $this->seriesRepository->findOneBy(['path' => $name]);
        /** @var array<string, Part> $parts also the missing ones */
        $parts = [];
        foreach ($series === null ? [] : $this->partRepository->findBy(['series' => $series]) as $part) {
            $parts[$part->getPath()] = $part;
        }

        $found = $this->finder->find($folder);
        $changed = false;
        foreach ($found as $path => $file) {
            // The keys of an array that look like a number are integers
            $path = (string) $path;
            $part = $parts[$path] ?? null;
            if ($part !== null && $part->getModified() === $file['modified'] && ($file['type'] === PartType::Folder || $part->getSize() === $file['size'])) {
                $changed = $changed || $part->isMissing();
                $part->setMissing(false);
                continue;
            }
            if (!mb_check_encoding($path, 'UTF-8') || mb_strlen($path) > Part::MAX_PATH) {
                $scan['errors'][] = self::error($name, mb_substr(mb_scrub($path), 0, 100), 'The name is too long, or it is not valid UTF-8.');
                continue;
            }

            $absolute = rtrim($folder . '/' . $path, '/');
            $content = $file['type'] === PartType::Folder ? $this->readFolder($absolute) : $this->readArchive($absolute, $file['size']);
            if ($content === null) {
                unset($found[$path]);
                continue;
            }
            if ($series === null) {
                $series = new Series($name);
                $this->entityManager->persist($series);
            }
            if ($part === null) {
                $part = $parts[$path] = $this->createPart($series, $path, $file['type']);
                $series->setUpdated(new \DateTimeImmutable());
                $this->entityManager->persist($part);
                ++$scan['added'];
            } else {
                $this->cacheManager->remove((string) $part->getId(), CoverUrlGenerator::FILTERS);
                ++$scan['updated'];
            }
            $part->setContent($content['pages'], $content['size'], $file['modified'], $content['error'])->setMissing(false);
            $changed = true;
        }
        if ($series === null) {
            return;
        }

        $present = [];
        foreach ($parts as $path => $part) {
            if (isset($found[$path])) {
                $present[] = $part;
            } elseif (!$part->isMissing()) {
                $part->setMissing(true);
                $changed = true;
                ++$scan['missing'];
            }
        }
        if ($changed) {
            PartOrder::apply($present);
        }
        $series->setMissing($present === []);
        $this->entityManager->flush();

        foreach ($present as $part) {
            if ($part->getError() !== null) {
                $scan['errors'][] = self::error($series->getPath(), $part->getName(), $part->getError());
            }
        }
    }

    /**
     * @return array{series: string, part: ?string, error: string}
     */
    private static function error(string $series, ?string $part, string $error): array
    {
        return ['series' => $series, 'part' => $part, 'error' => $error];
    }

    private function createPart(Series $series, string $path, PartType $type): Part
    {
        $part = new Part($series, $path, $type);
        $name = PartName::read($part->getName(), $series->getPath());
        if ($type === PartType::Folder && $name->number === null && $part->getFolder() !== '') {
            // "Chapter 12/images"
            $name = PartName::read(basename($part->getFolder()), $series->getPath());
        }

        return $part
            ->setKind($name->kind ?? (str_ends_with(strtolower($path), '.cbz') ? PartKind::Volume : PartKind::Chapter))
            ->setNumber($name->number);
    }

    /**
     * @return array{pages: int, size: int, error: ?string}
     */
    private function readFolder(string $folder): array
    {
        try {
            $pages = FolderPages::read($folder);

            return ['pages' => $pages->count(), 'size' => $pages->getSize(), 'error' => null];
        } catch (MangaException $e) {
            return ['pages' => 0, 'size' => 0, 'error' => $e->getMessage()];
        }
    }

    /**
     * @return array{pages: int, size: int, error: ?string}|null null for a .zip that holds something else than pages
     */
    private function readArchive(string $file, int $size): ?array
    {
        try {
            $pages = ArchivePages::read($file);
            if (str_ends_with(strtolower($file), '.zip') && ($pages->count() === 0 || $pages->hasDocuments())) {
                return null;
            }

            return ['pages' => $pages->count(), 'size' => $size, 'error' => $pages->count() === 0 ? 'There are no images in the archive.' : null];
        } catch (MangaException $e) {
            return ['pages' => 0, 'size' => $size, 'error' => $e->getMessage()];
        }
    }
}
