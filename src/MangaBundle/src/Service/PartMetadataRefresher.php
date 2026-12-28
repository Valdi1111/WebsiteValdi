<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\Ignore\IgnoreMatch;
use App\MangaBundle\Model\Ignore\IgnoreRules;
use App\MangaBundle\Model\PartName;
use App\MangaBundle\Model\PartOrder;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Refreshes some parts of a series: first from their files (pages, kind and number), then the volumes from MangaBaka,
 * which are found by that number.
 */
class PartMetadataRefresher
{
    public function __construct(
        private readonly MangaFolder              $folder,
        private readonly PartFinder               $finder,
        private readonly PartRepository           $partRepository,
        private readonly SeriesMetadataRepository $seriesMetadataRepository,
        private readonly PartCache                $cache,
        private readonly MetadataUpdater          $updater,
        private readonly EntityManagerInterface   $entityManager,
    ) {
    }

    /**
     * @param list<Part> $parts of the series
     *
     * @return array<string, string> why some of them could not be read, by path: they stay as they were
     *
     * @throws HttpClientException
     * @throws \UnexpectedValueException
     */
    public function refresh(Series $series, array $parts, bool $replaceLocked): array
    {
        clearstatcache(true);
        try {
            $root = $this->folder->getRoot($series->getLibrary());
            $rules = IgnoreRules::of($root)->enter($series->getPath());
            $found = $rules instanceof IgnoreMatch ? [] : $this->finder->find($root . '/' . $series->getPath(), $rules);
        } catch (MangaException $e) {
            return array_fill_keys(array_map(static fn (Part $part): string => $part->getPath(), $parts), $e->getMessage());
        } catch (\RuntimeException) {
            // The folder of the series is gone
            $found = [];
        }

        $errors = $contents = [];
        foreach ($parts as $part) {
            $file = $found[$part->getPath()] ?? null;
            if ($file === null) {
                $errors[$part->getPath()] = 'It is not in the folder of the series any more, or it is ignored.';
            } else {
                $contents[(int) $part->getId()] = $file + $this->read($part);
            }
        }

        // Many files take seconds: an admin may have corrected or deleted a part
        if (!$this->seriesMetadataRepository->reload($series)) {
            return $errors;
        }
        $all = $this->partRepository->findBySeries($series);
        $read = array_values(array_filter($all, static fn (Part $part): bool => isset($contents[$part->getId()])));
        foreach ($read as $part) {
            $this->apply($part, $contents[$part->getId()], $replaceLocked);
        }
        // The number decides the place
        PartOrder::apply($all);
        // An error of MangaBaka does not undo it
        $this->entityManager->flush();
        $this->updater->updateParts($series, $read, $replaceLocked);

        return $errors;
    }

    /**
     * @return array{pages: int, error: ?string}
     */
    private function read(Part $part): array
    {
        try {
            $count = $this->folder->openPart($part)->count();

            return ['pages' => $count, 'error' => $count === 0 ? 'There are no images in the archive.' : null];
        } catch (MangaException $e) {
            return ['pages' => 0, 'error' => $e->getMessage()];
        }
    }

    /**
     * Changes a part as if it was new: it follows the rules of MangaScanner, which opens only the files that changed and
     * keeps the kind and the number it gave first.
     *
     * @param array{size: int, modified: int, pages: int, error: ?string, ...} $content
     */
    private function apply(Part $part, array $content, bool $replaceLocked): void
    {
        $part->setContent($content['pages'], $content['size'], $content['modified'], $content['error']);
        $this->cache->forget([(int) $part->getId()]);

        if ($replaceLocked) {
            $part->setLockedFields(array_diff($part->getLockedFields(), ['kind', 'number']));
        }
        $name = PartName::of($part);
        if (!$part->isLocked('kind')) {
            $part->setKind($name->kind ?? $part->getSeries()->resolvePlainNumber()->kind($part->getPath()));
        }
        if (!$part->isLocked('number')) {
            $part->setNumber($name->number);
        }
    }
}
