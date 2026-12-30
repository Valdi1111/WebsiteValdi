<?php

namespace App\Tests\MangaBundle\Service\Relink;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Exception\LibraryConflictException;
use App\CoreBundle\Model\Metadata\CoverSource;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\PartMetadata;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Entity\SeriesMetadata;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\PlainNumber;
use App\MangaBundle\Model\ReadingDirection;
use App\MangaBundle\Model\ReadingMode;
use App\MangaBundle\Service\CoverStore;
use App\MangaBundle\Service\Relink\SeriesRelinker;
use App\MangaBundle\Service\ScanProgress;
use App\Tests\MangaBundle\MangaDatabaseTrait;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Relink" by hand, for a part that was renamed and for a series that was renamed or moved to another library.
 */
class SeriesRelinkerTest extends TestCase
{
    use MangaDatabaseTrait;

    private MangaFixture $fixture;
    private MangaFixture $second;
    private ScanProgress $scanProgress;
    private User $user;
    private User $other;

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
        $this->second = new MangaFixture();
        $this->library(1, $this->fixture->root);
        $this->library(2, $this->second->root);
        $this->scanProgress = new ScanProgress(new ArrayAdapter());
        $this->user = new User();
        $this->other = new User();
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
        $this->second->cleanup();
        new Filesystem()->remove(self::coverFolder());
    }

    public function testAPartThatWasRenamed(): void
    {
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg', '2.jpg', '3.jpg']);
        $this->fixture->archive('A/Extra.zip', ['1.jpg']);
        $this->scan(1);
        $gone = $this->part('A', 'Extra.zip')->setNumber(0.5)->setLockedFields(['number', 'cover']);
        $this->save(new Progress($gone, $this->user)->read(1, true));
        $this->save(new Progress($gone, $this->other)->read(1));
        rename($this->fixture->root . '/A/Extra.zip', $this->fixture->root . '/A/Vol 3 Special.cbz');
        $this->fixture->archive('A/Vol 3 Special.cbz', ['1.jpg', '2.jpg']);
        $this->scan(1);
        $target = $this->part('A', 'Vol 3 Special.cbz');
        $this->save(new Progress($target, $this->other)->read(2));
        $this->assertSame([DiskState::Missing, 3], [$gone->getState(), $gone->getPosition()], 'Last');

        $this->seriesRelinker()->relinkPart($gone, $target->getId());

        $this->assertCount(2, $this->parts);
        $this->assertSame($gone, $this->part('A', 'Vol 3 Special.cbz'), 'Its row stays, with all that hangs on it');
        $this->assertSame(1, $this->coverRuns, 'Its cover is made again, without a scan');
        $this->assertSame([DiskState::Present, 2, PartKind::Volume, 0.5, ['number', 'cover']], [$gone->getState(), $gone->getPageCount(), $gone->getKind(), $gone->getNumber(), $gone->getLockedFields()], 'The corrections of the old one, and the rest from the new name');
        $this->assertSame([1, 2], [$gone->getPosition(), $this->part('A', 'Chapter 1.zip')->getPosition()]);
        $this->assertSame([[1, true], [2, false]], array_map(fn (User $user): array => [$this->progressOf($user, $gone)->getPage(), $this->progressOf($user, $gone)->isFinished()], [$this->user, $this->other]));
        $this->assertCount(2, $this->progress);
    }

    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function testAPartLeftOutOfTheCountStaysOut(bool $old, bool $new): void
    {
        $this->fixture->archive('A/Notes.zip', ['1.jpg']);
        $this->scan(1);
        $gone = $this->part('A', 'Notes.zip')->setCounted($old);
        rename($this->fixture->root . '/A/Notes.zip', $this->fixture->root . '/A/The end.zip');
        $this->scan(1);
        $target = $this->part('A', 'The end.zip')->setCounted($new);

        $this->seriesRelinker()->relinkPart($gone, $target->getId());

        $this->assertSame($old && $new, $this->part('A', 'The end.zip')->isCounted());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool, array<string, mixed>}> the
     *         metadata of the part that is gone, the ones of the other one, whether its number is locked, and the result
     */
    public static function metadata(): iterable
    {
        yield 'only the old one was corrected' => [['description' => 'Mine', 'cover' => 'a'], [], false, ['description' => 'Mine', 'cover' => 'a', 'locked' => ['description', 'cover']]];
        yield 'the old one there, the number of the new one' => [['description' => 'Mine', 'cover' => 'a'], [], true, ['description' => 'Mine', 'cover' => 'a', 'locked' => ['description', 'cover']]];
        yield 'only the new one was corrected' => [[], ['release_date' => '2026-01-02', 'cover' => 'b'], false, ['release_date' => '2026-01-02', 'cover' => 'b', 'locked' => ['release_date', 'cover']]];
        yield 'each one something else' => [['description' => 'Mine'], ['release_date' => '2026-01-02', 'cover' => 'b'], false, ['description' => 'Mine', 'release_date' => '2026-01-02', 'cover' => 'b', 'locked' => ['description', 'release_date', 'cover']]];
        yield 'both the same: the old one counts' => [['description' => 'Mine', 'cover' => 'a'], ['description' => 'New', 'cover' => 'b'], false, ['description' => 'Mine', 'cover' => 'a', 'locked' => ['description', 'cover']]];
    }

    /**
     * @param array<string, string> $old
     * @param array<string, string> $new
     * @param array<string, mixed>  $expected
     */
    #[DataProvider('metadata')]
    public function testTheMetadataOfAPart(array $old, array $new, bool $isNumberLocked, array $expected): void
    {
        $this->fixture->archive('A/Vol 1.cbz', ['1.jpg']);
        $this->scan(1);
        $gone = $this->part('A', 'Vol 1.cbz');
        rename($this->fixture->root . '/A/Vol 1.cbz', $this->fixture->root . '/A/First.cbz');
        $this->scan(1);
        $target = $this->part('A', 'First.cbz');
        $isNumberLocked && $target->setNumber(1)->setLockedFields(['number']);
        foreach ([[$gone, $old], [$target, $new]] as [$part, $values]) {
            if ($values !== []) {
                $this->save($row = new PartMetadata($part)->edit($values['description'] ?? null, $values['release_date'] ?? null));
                isset($values['cover']) && $this->chooseCover($row, $values['cover']);
            }
        }

        $this->seriesRelinker()->relinkPart($gone, $target->getId());

        $this->assertCount(1, $this->parts);
        $part = array_first($this->parts);
        $this->assertSame([1.0, 'First.cbz'], [$isNumberLocked ? $part->getNumber() : 1.0, $part->getPath()]);
        $row = $this->partMetadata[$part->getId()];
        $this->assertSame([$part, 1], [$row->getPart(), count($this->partMetadata)]);
        $this->assertSame([$expected['description'] ?? null, $expected['release_date'] ?? null, $expected['locked']], [$row->getDescription(), $row->getReleaseDate(), $row->getLockedFields()]);
        $this->assertSame(isset($expected['cover']) ? [$row->getCoverPath() => $expected['cover']] : [], $this->storedCovers());
    }

    public function testWhatAPartIsNotRelinkedWith(): void
    {
        foreach (['A/Chapter 1.zip', 'A/Chapter 2.zip', 'A/Chapter 3.zip', 'B/Chapter 1.zip'] as $archive) {
            $this->fixture->archive($archive, ['1.jpg']);
        }
        $this->scan(1);
        $this->fixture->remove('A/Chapter 1.zip');
        $this->fixture->remove('A/Chapter 2.zip');
        $this->scan(1);
        $gone = $this->part('A', 'Chapter 1.zip');

        $this->assertRefused(Response::HTTP_UNPROCESSABLE_ENTITY, fn () => $this->seriesRelinker()->relinkPart($this->part('A', 'Chapter 3.zip'), $gone->getId()));
        foreach ([$this->part('A', 'Chapter 2.zip'), $gone, $this->part('B', 'Chapter 1.zip')] as $target) {
            $this->assertRefused(Response::HTTP_NOT_FOUND, fn () => $this->seriesRelinker()->relinkPart($gone, $target->getId()));
        }
        $this->assertRefused(Response::HTTP_NOT_FOUND, fn () => $this->seriesRelinker()->relinkPart($gone, 999));
        $this->assertCount(4, $this->parts);
    }

    public function testTheCandidates(): void
    {
        foreach (['Old/Chapter 1.zip', 'Old/Chapter 2.zip', 'Old/Chapter 3.zip', 'Another/Chapter 1.zip'] as $archive) {
            $this->fixture->archive($archive, ['1.jpg']);
        }
        $this->scan(1);
        $this->fixture->remove('Old');
        $this->scan(1);
        foreach (['New/Chapter 1.cbz', 'New/Ch. 2.zip', 'New/Chapter 9.zip', 'Nothing/Volume 1.cbz'] as $archive) {
            $this->second->archive($archive, ['1.jpg']);
        }
        $this->scan(2);

        $candidates = $this->seriesRelinker()->candidates($this->find('Old'));

        $this->assertSame([['New', 2, 3], ['Another', 1, 1], ['Nothing', 0, 1]], array_map(static fn (array $item): array => [$item['title'], $item['matches'], $item['parts_count']], $candidates));
        $this->assertSame(['id' => $this->find('New')->getId(), 'title' => 'New', 'path' => 'New', 'library_id' => 2, 'library' => 'Library 2', 'parts_count' => 3, 'matches' => 2], $candidates[0]);
    }

    public function testASeriesMovedToAnotherLibrary(): void
    {
        foreach (['Season 1/Chapter 1.zip', 'Season 1/Chapter 2.zip', 'Chapter 7', 'Chapter 8.zip', 'Chapter 5.zip'] as $part) {
            str_ends_with($part, '.zip') ? $this->fixture->archive("Old/$part", ['1.jpg', '2.jpg']) : $this->fixture->folder("Old/$part", ['1.jpg', '2.jpg']);
        }
        $this->fixture->archive('Stays/Chapter 1.zip', ['1.jpg']);
        $this->scan(1);
        $series = $this->find('Old')->setTitle('A better title')->setReadingMode(ReadingMode::Strip);
        $old = $this->parts;
        $this->part('Old', 'Chapter 8.zip')->setNumber(80)->setLockedFields(['number']);
        foreach ($this->parts as $part) {
            $this->save(new Progress($part, $this->user)->read(2));
        }
        $this->save(new Progress($this->part('Old', 'Chapter 7'), $this->other)->read(1, true));
        $this->fixture->remove('Old');
        $this->scan(1);
        // The same path, another format, another name with the same number, a new one; "Chapter 5" is not there
        foreach (['Season 1/Chapter 1.zip', 'Season 1/Chapter 2.cbz', 'Ep. 7.zip', 'Chapter 8.zip', 'Chapter 9.zip'] as $part) {
            $this->second->archive("New/$part", ['1.jpg']);
        }
        $this->scan(2);
        $new = $this->find('New')->setPlainNumber(PlainNumber::Volume)->setReadingMode(ReadingMode::Pages)->setReadingDirection(ReadingDirection::LeftToRight);
        $added = $this->part('New', 'Chapter 9.zip');
        $this->save(new Progress($added, $this->other)->read(1));
        $this->save(new Progress($this->part('New', 'Ep. 7.zip'), $this->user)->read(1, true));

        $relinked = $this->seriesRelinker()->relinkSeries($series, $new->getId());

        $this->assertSame([$series, $this->library(2), 'New', DiskState::Present], [$relinked, $series->getLibrary(), $series->getPath(), $series->getState()]);
        $this->assertSame(['A better title', ReadingMode::Strip, ReadingDirection::LeftToRight, PlainNumber::Volume], [$series->getTitle(), $series->getReadingMode(), $series->getReadingDirection(), $series->getPlainNumber()], 'What the old one says, then what the new one does');
        $this->assertNotContains($new, $this->series);
        $this->assertSame([
            '1 Season 1/Chapter 1.zip Chapter 1 present', '2 Season 1/Chapter 2.cbz Chapter 2 present', '3 Ep. 7.zip Chapter 7 present',
            '4 Chapter 9.zip Chapter 9 present', '5 Chapter 8.zip Chapter 80 present', '6 Chapter 5.zip Chapter 5 missing',
        ], $this->summary($series));
        $this->assertSame($old, array_intersect_key($this->parts, $old), 'Every row of the old series is there');
        $this->assertContains($added, $this->parts);
        $this->assertSame([1, true], [$this->progressOf($this->user, $this->part('New', 'Ep. 7.zip'))->getPage(), $this->progressOf($this->user, $this->part('New', 'Ep. 7.zip'))->isFinished()], 'The place in the new one counts');
        $this->assertTrue($this->progressOf($this->other, $this->part('New', 'Ep. 7.zip'))->isFinished());
        $this->assertSame(1, $this->progressOf($this->user, $this->part('New', 'Season 1/Chapter 1.zip'))->getPage(), 'There is only one page now');
        $this->assertCount(8, $this->progress);

        $scan = $this->scan(2);
        $this->assertSame([0, 0, 0], [$scan['added'], $scan['updated'], $scan['missing']]);
    }

    #[DataProvider('originalUrls')]
    public function testWhereASeriesComesFrom(?string $old, ?string $new, string $expected): void
    {
        [$gone, $series] = $this->movedSeries();
        // The translation group follows the same rule
        $gone->setOriginalUrl($old)->setTranslationGroup($old);
        $series->setOriginalUrl($new)->setTranslationGroup($new);

        $this->seriesRelinker()->relinkSeries($gone, $series->getId());

        $this->assertSame([$expected, $expected], [$gone->getOriginalUrl(), $gone->getTranslationGroup()]);
    }

    /**
     * @return iterable<string, array{?string, ?string, string}> of the series that is gone, of the new one, after it
     */
    public static function originalUrls(): iterable
    {
        yield 'only the old one says it' => ['https://example.com/old', null, 'https://example.com/old'];
        yield 'only the new one says it' => [null, 'https://example.com/new', 'https://example.com/new'];
        yield 'both say it' => ['https://example.com/old', 'https://example.com/new', 'https://example.com/old'];
    }

    public function testTheMetadataOfASeries(): void
    {
        [$gone, $new] = $this->movedSeries();
        $this->save($old = new SeriesMetadata($gone->setMangabakaId(5))->edit('Mine', [], [], [], null, null));
        $this->save($row = new SeriesMetadata($new->setMangabakaId(6))->edit('New', ['Someone'], [], [], null, 2020));
        $row->lock('title');
        $new->setTitle('A corrected title');
        $this->chooseCover($row, 'b');
        $part = $this->part('New', 'Chapter 1.zip');
        $this->save($partRow = new PartMetadata($part)->edit('Of the part', null));
        $this->chooseCover($partRow, 'c');

        $this->seriesRelinker()->relinkSeries($gone, $new->getId());

        $this->assertSame([$gone->getId() => $old], $this->seriesMetadata);
        $this->assertSame([5, 'A corrected title'], [$gone->getMangabakaId(), $gone->getTitle()]);
        $this->assertSame(['Mine', ['Someone'], 2020, ['title', 'description', 'authors', 'year', 'cover']], [$old->getDescription(), $old->getAuthors(), $old->getYear(), $old->getLockedFields()]);
        $kept = array_first($this->partMetadata);
        $this->assertSame(['Of the part', $gone], [$kept->getDescription(), $kept->getPart()->getSeries()]);
        $this->assertEqualsCanonicalizing([$old->getCoverPath() => 'b', $kept->getCoverPath() => 'c'], $this->storedCovers());
    }

    #[DataProvider('triedMatches')]
    public function testASeriesWithoutAMatchTakesTheOneOfTheNewFolder(bool $isTried): void
    {
        [$gone, $new] = $this->movedSeries();
        if ($isTried) {
            $this->save(new SeriesMetadata($gone)->edit('Mine', [], [], [], null, null)->setMatch(false, new \DateTimeImmutable()));
        }
        $this->save($row = new SeriesMetadata($new->setMangabakaId(6))->edit('New', ['Someone'], [], [], null, 2020)->setMatch(true, new \DateTimeImmutable('2026-01-02')));
        $this->coverStore()->write('series/' . $new->getId() . '/' . CoverStore::version('b'), 'b');
        $row->setCover(CoverSource::Provider, CoverStore::version('b'))->setLockedFields([]);

        $this->seriesRelinker()->relinkSeries($gone, $new->getId());

        $kept = $this->seriesMetadata[$gone->getId()];
        $this->assertSame($gone, $kept->getSeries());
        $this->assertSame([6, true, ['Someone'], $isTried ? 'Mine' : 'New', $isTried ? ['description'] : []], [$gone->getMangabakaId(), $kept->isMatchManual(), $kept->getAuthors(), $kept->getDescription(), $kept->getLockedFields()]);
        $this->assertSame([$kept->getCoverPath() => 'b'], $this->storedCovers());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function triedMatches(): iterable
    {
        yield 'nobody looked for it' => [false];
        yield 'none was found, and an admin wrote something' => [true];
    }

    public function testASeriesWithoutATitleOfItsOwnFollowsItsFolder(): void
    {
        $this->fixture->archive('Old/Chapter 1.zip', ['1.jpg']);
        $this->scan(1);
        $series = $this->find('Old');
        rename($this->fixture->root . '/Old', $this->fixture->root . '/New');
        $this->scan(1);

        $this->seriesRelinker()->relinkSeries($series, $this->find('New')->getId());

        $this->assertSame(['New', 'New', [$series]], [$series->getTitle(), $series->getPath(), array_values($this->series)]);
    }

    public function testAMatchedSeriesKeepsTheTitleOfMangaBaka(): void
    {
        $this->fixture->archive('Old/Chapter 1.zip', ['1.jpg']);
        $this->scan(1);
        $series = $this->find('Old')->setMangabakaId(1995);
        rename($this->fixture->root . '/Old', $this->fixture->root . '/New');
        $this->scan(1);

        $this->seriesRelinker()->relinkSeries($series, $this->find('New')->getId());

        $this->assertSame(['Old', 'New', [$series]], [$series->getTitle(), $series->getPath(), array_values($this->series)]);
    }

    public function testALockedTitleStaysAlsoWhenItIsTheNameOfTheFolder(): void
    {
        [$gone, $new] = $this->movedSeries();
        $this->save(new SeriesMetadata($gone)->lock('title'));

        $this->seriesRelinker()->relinkSeries($gone, $new->getId());

        $this->assertSame(['Old', 'New'], [$gone->getTitle(), $gone->getPath()]);
    }

    /**
     * "Chapter 1" of two seasons is not one part.
     */
    public function testANumberThatIsThereTwiceMatchesNothing(): void
    {
        foreach (['Old/Season 1/Chapter 1.zip', 'Old/Season 2/Chapter 1.zip'] as $archive) {
            $this->fixture->archive($archive, ['1.jpg']);
        }
        $this->scan(1);
        $this->fixture->remove('Old');
        $this->fixture->archive('New/Season 1/Chapter 1.zip', ['1.jpg']);
        $this->fixture->archive('New/Season 3/Chapter 1.zip', ['1.jpg']);
        $this->scan(1);

        $this->assertSame(1, $this->seriesRelinker()->candidates($this->find('Old'))[0]['matches']);
    }

    public function testWhatASeriesIsNotRelinkedWith(): void
    {
        foreach (['A', 'B', 'C'] as $name) {
            $this->fixture->archive("$name/Chapter 1.zip", ['1.jpg']);
        }
        $this->scan(1);
        $this->fixture->remove('A');
        $this->fixture->remove('B');
        $this->scan(1);
        $gone = $this->find('A');

        $this->assertRefused(Response::HTTP_UNPROCESSABLE_ENTITY, fn () => $this->seriesRelinker()->relinkSeries($this->find('C'), $gone->getId()));
        foreach ([$this->find('B')->getId(), $gone->getId(), 999] as $target) {
            $this->assertRefused(Response::HTTP_NOT_FOUND, fn () => $this->seriesRelinker()->relinkSeries($gone, $target));
        }
        $this->assertCount(3, $this->series);
    }

    public function testNothingWhileAScanOfOneOfTheLibrariesRuns(): void
    {
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
        $this->fixture->archive('B/Chapter 1.zip', ['1.jpg']);
        $this->scan(1);
        $this->fixture->remove('A');
        $this->scan(1);
        $this->second->archive('A/Chapter 1.zip', ['1.jpg']);
        $this->scan(2);
        $new = array_find($this->series, fn (Series $series): bool => $series->getLibrary() === $this->library(2));
        foreach ([1, 2] as $library) {
            $progress = $this->scanProgress->of($this->library($library));
            $progress->start();
            try {
                $this->seriesRelinker()->relinkSeries($this->find('A'), $new->getId());
                $this->fail("Not refused for the library $library");
            } catch (LibraryConflictException) {
                $this->assertContains($new, $this->series);
            }
            $progress->save(['status' => 'completed'] + $progress->get());
        }
    }

    /**
     * @return array{Series, Series} the one that is gone, and the one it is now in the other library
     */
    private function movedSeries(): array
    {
        $this->fixture->archive('Old/Chapter 1.zip', ['1.jpg']);
        $this->fixture->archive('Stays/Chapter 1.zip', ['1.jpg']);
        $this->scan(1);
        $this->fixture->remove('Old');
        $this->scan(1);
        $this->second->archive('New/Chapter 1.zip', ['1.jpg']);
        $this->scan(2);

        return [$this->find('Old'), $this->find('New')];
    }

    private function chooseCover(PartMetadata|SeriesMetadata $row, string $image): void
    {
        $row->setCover(CoverSource::Upload, CoverStore::version($image))->lock('cover');
        $this->coverStore()->write((string) $row->getCoverPath(), $image);
    }

    /**
     * @return array<string, string> content by path
     */
    private function storedCovers(): array
    {
        $root = self::coverFolder() . '/';
        $covers = [];
        foreach (glob($root . '*/*/*') ?: [] as $file) {
            $covers[substr($file, strlen($root))] = (string) file_get_contents($file);
        }

        return $covers;
    }

    private function assertRefused(int $status, callable $action): void
    {
        try {
            $action();
            $this->fail('Not refused');
        } catch (MangaException $e) {
            $this->assertSame($status, $e->getStatusCode(), $e->getMessage());
        }
    }

    private function seriesRelinker(): SeriesRelinker
    {
        return new SeriesRelinker($this->seriesRepository(), $this->partRepository(), $this->relinker(), $this->relinkedMetadata(), $this->rowRemover(), $this->scanner($this->scanProgress), $this->scanProgress, $this->entityManager());
    }

    /**
     * @return array<string, mixed>
     */
    private function scan(int $library): array
    {
        clearstatcache();

        return $this->scanner(new ScanProgress(new ArrayAdapter()))->scan($this->library($library));
    }

    private function find(string $path): Series
    {
        return array_find($this->series, static fn (Series $series): bool => $series->getPath() === $path) ?? $this->fail("No series $path");
    }

    private function part(string $series, string $path): Part
    {
        return array_find($this->parts, static fn (Part $part): bool => $part->getSeries()->getPath() === $series && $part->getPath() === $path) ?? $this->fail("No part $path");
    }

    private function progressOf(User $user, Part $part): Progress
    {
        return array_find($this->progress, static fn (Progress $progress): bool => $progress->getUser() === $user && $progress->getPart() === $part) ?? $this->fail('No progress');
    }

    /**
     * @return list<string> the parts in their order: "1 Chapter 1.zip Chapter 1 present"
     */
    private function summary(Series $series): array
    {
        return array_map(static fn (Part $part): string => sprintf('%d %s %s %s', $part->getPosition(), $part->getPath(), $part->getLabel(), $part->getState()->value), $this->partRepository()->findBySeries($series));
    }
}
