<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\Ignore\IgnoreMatch;
use App\MangaBundle\Model\Ignore\IgnoreRules;
use App\MangaBundle\Model\Pages\ArchivePages;
use App\MangaBundle\Model\Pages\FolderPages;
use App\MangaBundle\Model\PartName;
use App\MangaBundle\Model\PartOrder;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\ProgressRepository;
use App\MangaBundle\Repository\SeriesRepository;
use App\MangaBundle\Service\Relink\Relinker;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Brings the series and the parts of a library in line with its folder, one series after the other, and tells its
 * progress (ScanProgress).
 *
 * A file or a folder that did not change since the last scan is not opened again. What an admin corrected stays: the
 * title, the kind and the number come from the names once, when a series or a part is found for the first time. What a
 * .mangaignore covers (IgnoreRules) is as if it were not there, but its rows stay.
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
        private readonly ProgressRepository     $progressRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly PartCache              $cache,
        private readonly RowRemover             $rowRemover,
        private readonly Relinker               $relinker,
        private readonly ScanProgress           $progress,
        private readonly CoverWarmup            $covers,
    ) {
    }

    /**
     * It clears the entity manager: the library given is no longer managed after it.
     *
     * @return Scan
     */
    public function scan(Library $library): array
    {
        $id = $library->getId();
        $progress = $this->progress->of($library);
        $scan = $progress->start();
        // The worker that scans lives longer than a scan
        clearstatcache(true);
        $gone = [];
        foreach ($this->seriesRepository->findBy(['library' => $library, 'state' => [DiskState::Present, DiskState::Ignored]]) as $series) {
            $gone[$series->getPath()] = true;
        }

        try {
            $root = $this->folder->getRoot($library);
            $names = $this->folder->listSeries($library);
            // What the mount point of a disk that is not mounted looks like
            if ($names === [] && $gone !== []) {
                throw MangaException::unavailable();
            }
            $rules = IgnoreRules::of($root);
        } catch (MangaException $e) {
            return $progress->save(['status' => 'failed', 'error' => $e->getMessage()] + $scan);
        }

        $scan['total'] = count($names);
        foreach ($names as $name) {
            $this->entityManager->clear();
            $library = $this->entityManager->find(Library::class, $id);
            if ($library === null) {
                return $progress->save(['status' => 'failed', 'error' => 'The library was deleted.'] + $scan);
            }
            unset($gone[$name]);
            try {
                if (mb_check_encoding($name, 'UTF-8')) {
                    $this->scanSeries($library, $rules, $root, $name, $scan);
                } else {
                    $scan['errors'][] = self::error(mb_scrub($name), null, 'The name of the folder is not valid UTF-8.');
                }
            } catch (\RuntimeException $e) {
                // Nothing can be said of its parts: they stay as they are
                $scan['errors'][] = self::error($name, null, $e instanceof MangaException ? $e->getMessage() : 'A folder or a file of the series cannot be read.');
            }
            ++$scan['processed'];
            $progress->save($scan);
        }

        foreach (array_keys($gone) as $path) {
            $this->seriesIsGone($library, (string) $path, $scan);
        }
        $this->entityManager->flush();

        return $progress->save(['status' => 'completed'] + $scan);
    }

    /**
     * Brings some series in line at once, after an admin changed their files, their rules or their rows.
     *
     * @param list<string> $names of their folders
     *
     * @throws MangaException when the folder of the library, or a part of a series, cannot be read
     */
    public function refresh(Library $library, array $names): void
    {
        clearstatcache(true);
        $root = $this->folder->getRoot($library);
        $rules = IgnoreRules::of($root);
        $result = ['added' => 0, 'updated' => 0, 'missing' => 0, 'errors' => []];
        foreach (array_unique($names) as $name) {
            if (is_link($root . '/' . $name) || !is_dir($root . '/' . $name)) {
                $this->seriesIsGone($library, $name, $result);
                continue;
            }
            try {
                $this->scanSeries($library, $rules, $root, $name, $result, true);
            } catch (\RuntimeException $e) {
                throw $e instanceof MangaException ? $e : MangaException::unreadable(sprintf('A folder or a file of "%s" cannot be read.', $name));
            }
        }
        $this->entityManager->flush();
        // After a scan its command does it, once for every library
        $this->covers->start();
    }

    /**
     * @param array{added: int, updated: int, missing: int, errors: list<array{series: string, part: ?string, error: string}>} $scan what it did is added to it
     * @param bool $reorder gives every part its place again, also when nothing changed on the disk
     */
    private function scanSeries(Library $library, IgnoreRules $rules, string $root, string $name, array &$scan, bool $reorder = false): void
    {
        $series = $this->seriesRepository->findOneBy(['library' => $library, 'path' => $name]);
        $rules = $rules->enter($name);
        if ($rules instanceof IgnoreMatch) {
            $this->seriesIsIgnored($series);

            return;
        }
        $folder = $root . '/' . $name;
        $ignored = [];
        $found = $this->finder->find($folder, $rules, $ignored);
        /** @var array<string, Part> $parts also the missing and the ignored ones */
        $parts = [];
        foreach ($series === null ? [] : $this->partRepository->findBy(['series' => $series]) as $part) {
            $parts[$part->getPath()] = $part;
        }

        foreach ($found as $path => $file) {
            // The keys of an array that look like a number are integers
            $path = (string) $path;
            $part = $parts[$path] ?? null;
            if ($part !== null && $part->getModified() === $file['modified'] && $part->getSize() === $file['size']) {
                $found[$path]['pages'] = $part->getPageCount();
                continue;
            }
            if (!mb_check_encoding($path, 'UTF-8') || mb_strlen($path) > Part::MAX_PATH) {
                $scan['errors'][] = self::error($name, mb_substr(mb_scrub($path), 0, 100), 'The name is too long, or it is not valid UTF-8.');
                unset($found[$path]);
                continue;
            }
            $absolute = rtrim($folder . '/' . $path, '/');
            $content = $file['type'] === PartType::Folder ? $this->readFolder($absolute) : $this->readArchive($absolute, $file['size']);
            if ($content === null) {
                unset($found[$path]);
                continue;
            }
            $found[$path] = ['type' => $file['type'], 'pages' => $content['pages'], 'content' => $content + $file];
        }
        if ($series === null) {
            if ($found === []) {
                return;
            }
            $series = new Series($library, $name);
            $this->entityManager->persist($series);
        }

        $gone = array_filter($parts, static fn (Part $part): bool => !isset($found[$part->getPath()]) && !self::isCovered($part->getPath(), $ignored));
        $followed = $this->relinker->followFormats($parts, array_values($gone), $found);
        $changed = $reorder || $followed !== $parts;
        $parts = $followed;

        foreach ($found as $path => $file) {
            $path = (string) $path;
            $part = $parts[$path] ?? null;
            $content = $file['content'] ?? null;
            if ($part === null) {
                $part = $parts[$path] = $this->createPart($series, $path, $file['type']);
                $series->setUpdated(new \DateTimeImmutable());
                $this->entityManager->persist($part);
                ++$scan['added'];
            } elseif ($content !== null) {
                $this->cache->forget([(int) $part->getId()]);
                ++$scan['updated'];
            }
            if ($content !== null) {
                $part->setContent($content['pages'], $content['size'], $content['modified'], $content['error']);
            }
            $changed = $changed || $content !== null || !$part->isPresent();
            $part->setState(DiskState::Present);
        }

        $unread = $this->findIgnoredAndUnread(array_filter($parts, static fn (Part $part): bool => !isset($found[$part->getPath()]) && !self::isCovered($part->getPath(), $ignored)));
        $this->rowRemover->removeParts($unread);
        $parts = array_filter($parts, static fn (Part $part): bool => !in_array($part, $unread, true));
        foreach ($parts as $path => $part) {
            if (isset($found[$path])) {
                continue;
            }
            $covered = self::isCovered((string) $path, $ignored);
            if (!$covered && $part->isPresent()) {
                ++$scan['missing'];
            }
            $state = $covered ? DiskState::Ignored : DiskState::Missing;
            $changed = $changed || $part->getState() !== $state;
            $part->setState($state);
        }
        if ($changed) {
            PartOrder::apply($parts);
        }
        if ($parts === [] && $ignored === []) {
            // An admin removed its last part
            $this->rowRemover->removeSeries($series);
        }
        // With all its parts ignored it is not missing: its page lists them
        $series->setState($found !== [] || $ignored !== [] ? DiskState::Present : DiskState::Missing);
        $this->entityManager->flush();

        foreach ($parts as $part) {
            if ($part->isPresent() && $part->getError() !== null) {
                $scan['errors'][] = self::error($series->getPath(), $part->getName(), $part->getError());
            }
        }
    }

    /**
     * Whether a part is ignored, or in a folder that is.
     *
     * @param array<string, IgnoreMatch> $ignored by path
     */
    private static function isCovered(string $path, array $ignored): bool
    {
        for ($folder = $path; $folder !== '.' && $folder !== ''; $folder = dirname($folder)) {
            if (isset($ignored[$folder])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ones of these parts, whose files are gone, that nobody would miss: they were ignored, and no user has a progress
     * in them. The files may also be on a disk that is not there now.
     *
     * @param array<Part> $gone
     *
     * @return list<Part>
     */
    private function findIgnoredAndUnread(array $gone): array
    {
        $ignored = array_values(array_filter($gone, static fn (Part $part): bool => $part->getState() === DiskState::Ignored));
        $read = $ignored === [] ? [] : $this->progressRepository->findRead($ignored);

        return array_values(array_filter($ignored, static fn (Part $part): bool => !in_array((int) $part->getId(), array_map(intval(...), $read), true)));
    }

    private function seriesIsIgnored(?Series $series): void
    {
        if ($series === null) {
            return;
        }
        $series->setState(DiskState::Ignored);
        foreach ($this->partRepository->findBy(['series' => $series]) as $part) {
            if ($part->isPresent()) {
                $part->setState(DiskState::Ignored);
            }
        }
        $this->entityManager->flush();
    }

    /**
     * @param array{missing: int, ...} $scan
     */
    private function seriesIsGone(Library $library, string $path, array &$scan): void
    {
        $series = $this->seriesRepository->findOneBy(['library' => $library, 'path' => $path]);
        if ($series === null) {
            return;
        }
        $parts = $this->partRepository->findBy(['series' => $series]);
        $wasIgnored = $series->getState() === DiskState::Ignored;
        if ($parts === [] || ($wasIgnored && $this->progressRepository->findRead($parts) === [])) {
            $this->rowRemover->removeSeries($series);

            return;
        }
        $series->setState(DiskState::Missing);
        foreach ($parts as $part) {
            $scan['missing'] += (int) $part->isPresent();
            // The parts that are ignored in a series that is not wait for it to come back
            if ($wasIgnored || $part->isPresent()) {
                $part->setState(DiskState::Missing);
            }
        }
        PartOrder::apply($parts);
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
        $name = PartName::of($part);

        return $part
            ->setKind($name->kind ?? $series->resolvePlainNumber()->kind($path))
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
