<?php

namespace App\MangaBundle\Service\Relink;

use App\CoreBundle\Exception\LibraryConflictException;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\PartMatcher;
use App\MangaBundle\Model\ReadingDirection;
use App\MangaBundle\Model\ReadingMode;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\SeriesRepository;
use App\MangaBundle\Service\MangaScanner;
use App\MangaBundle\Service\RowRemover;
use App\MangaBundle\Service\ScanProgress;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Relink" of the admins: a series or a part that is gone from the disk goes on with the folder or the file that an admin
 * says it is now. The row of the one that is gone stays, with what hangs on it, and the other row goes (Relinker).
 */
class SeriesRelinker
{
    public function __construct(
        private readonly SeriesRepository       $seriesRepository,
        private readonly PartRepository         $partRepository,
        private readonly Relinker               $relinker,
        private readonly RelinkedMetadata       $metadata,
        private readonly RowRemover             $rowRemover,
        private readonly MangaScanner           $scanner,
        private readonly ScanProgress           $scanProgress,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws MangaException           when the first one is on the disk, or the other one is not, or is of another series
     * @throws LibraryConflictException while a scan of the library is waiting or running
     */
    public function relinkPart(Part $gone, int $target): void
    {
        $series = $gone->getSeries();
        $this->scanProgress->assertNoScan($series->getLibrary());
        if ($gone->getState() !== DiskState::Missing) {
            throw MangaException::unreadable('It is still on the disk: only what is gone can be relinked.');
        }
        $part = $this->partRepository->find($target);
        if ($part === null || $part->getSeries() !== $series || !$part->isPresent()) {
            throw MangaException::notFound('The volume or the chapter to relink it to was not found in this series.');
        }
        $this->relinker->merge([[$gone, $part]], false);
        $this->scanner->refresh($series->getLibrary(), [$series->getPath()]);
    }

    /**
     * The series of every library that are on the disk, the ones with the most parts in common first.
     *
     * @return list<array{id: int, title: string, path: string, library_id: int, library: string, parts_count: int, matches: int}>
     */
    public function candidates(Series $gone): array
    {
        $parts = [];
        foreach ($this->partRepository->findPresentKeys() as $key) {
            $parts[$key['series']][] = $key;
        }
        $old = array_map(PartMatcher::key(...), $this->partRepository->findBy(['series' => $gone]));

        $candidates = [];
        foreach ($this->seriesRepository->findInLibraries() as $series) {
            if ($series === $gone) {
                continue;
            }
            $new = $parts[$series->getId()] ?? [];
            $candidates[] = [
                'id' => (int) $series->getId(),
                'title' => $series->getTitle(),
                'path' => $series->getPath(),
                'library_id' => (int) $series->getLibraryId(),
                'library' => $series->getLibrary()->getName(),
                'parts_count' => count($new),
                'matches' => count(PartMatcher::match($old, $new)),
            ];
        }
        // Stable: by title among the ones with the same matches
        usort($candidates, static fn (array $a, array $b): int => $b['matches'] <=> $a['matches']);

        return $candidates;
    }

    /**
     * What only one of the two series has stays: the parts that are gone as missing ones, the new ones as they are.
     *
     * @throws MangaException           when the first one is on the disk, or the other one is not
     * @throws LibraryConflictException while a scan of one of their libraries is waiting or running
     */
    public function relinkSeries(Series $gone, int $target): Series
    {
        $this->scanProgress->assertNoScan($gone->getLibrary());
        if ($gone->getState() !== DiskState::Missing) {
            throw MangaException::unreadable('It is still on the disk: only what is gone can be relinked.');
        }
        $series = $this->seriesRepository->find($target);
        if ($series === null || $series === $gone || !$series->isPresent()) {
            throw MangaException::notFound('The series to relink it to was not found.');
        }
        $library = $series->getLibrary();
        $this->scanProgress->assertNoScan($library);
        $path = $series->getPath();

        // Several flushes, because Doctrine writes the new rows before it deletes the old ones, and their paths are unique
        $this->entityManager->wrapInTransaction(function () use ($gone, $series, $library, $path): void {
            $old = $this->byId($gone);
            $new = $this->byId($series);
            $matches = PartMatcher::match(array_values(array_map(PartMatcher::key(...), $old)), array_values(array_map(PartMatcher::key(...), $new)));
            $pairs = array_map(static fn (int $id, int $other): array => [$old[$id], $new[$other]], array_keys($matches), $matches);
            foreach ([...array_diff_key($new, array_flip($matches)), ...$this->relinker->merge($pairs, false)] as $part) {
                $part->setSeries($gone);
            }
            if ($gone->getTitle() === $gone->getPath() && $gone->getMangabakaId() === null && !$this->metadata->isTitleLocked($gone)) {
                // Nobody had given it a title, and MangaBaka has not the same one: it follows its folder
                $gone->setTitle($series->getTitle());
            }
            if ($gone->getReadingMode() === ReadingMode::Automatic) {
                $gone->setReadingMode($series->getReadingMode());
            }
            if ($gone->getReadingDirection() === ReadingDirection::Automatic) {
                $gone->setReadingDirection($series->getReadingDirection());
            }
            $gone->setPlainNumber($gone->getPlainNumber() ?? $series->getPlainNumber());
            $gone->setOriginalUrl($gone->getOriginalUrl() ?? $series->getOriginalUrl());
            $gone->setTranslationGroup($gone->getTranslationGroup() ?? $series->getTranslationGroup());
            $this->metadata->keepSeries($gone, $series);
            $this->entityManager->flush();
            $this->rowRemover->removeSeries($series);
            $this->entityManager->flush();
            $gone->relink($library, $path)->setState(DiskState::Present);
            $this->entityManager->flush();
        });
        $this->scanner->refresh($library, [$path]);

        return $gone;
    }

    /**
     * @return array<int, Part>
     */
    private function byId(Series $series): array
    {
        $parts = [];
        foreach ($this->partRepository->findBy(['series' => $series]) as $part) {
            $parts[(int) $part->getId()] = $part;
        }

        return $parts;
    }
}
