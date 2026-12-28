<?php

namespace App\Tests\MangaBundle\Service;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Service\CoverUrlGenerator;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\MangaScanner;
use App\MangaBundle\Service\PartCache;
use App\MangaBundle\Service\PartFinder;
use App\MangaBundle\Service\ScanProgress;
use App\Tests\MangaBundle\MangaDatabaseTrait;
use App\Tests\MangaBundle\MangaFixture;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The scan of the temporary folder of a library, with the tables in memory:
 * - what is a series and what is a part, for archives and folders at any depth;
 * - what a second scan does: nothing for what did not change, the new parts, the ones that are gone or back;
 * - a broken archive is on its part, and what an admin corrected stays;
 * - an empty or missing folder marks nothing as missing;
 * - a scan changes only the series of its library, and takes the ones stored before the libraries with all they have.
 */
class MangaScannerTest extends TestCase
{
    use MangaDatabaseTrait;

    private MangaFixture $fixture;
    private Library $library;
    private ScanProgress $scanProgress;

    /** @var list<array{string, list<string>}> covers removed from the cache: path and filters */
    private array $removedCovers = [];

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
        $this->library = $this->library(1, $this->fixture->root);
        $this->scanProgress = new ScanProgress(new ArrayAdapter());
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testTheThreeWaysAMangaIsOnTheDisk(): void
    {
        $this->fixture->archive('Manga/Manga v02 (2020).cbz', ['1.jpg', '2.jpg']);
        $this->fixture->archive('Manga/Manga v01 (2020).cbz', ['1.jpg']);
        foreach ([1, 2, 10] as $chapter) {
            $this->fixture->archive("Zip Manhwa/Chapter $chapter.zip", ['inner/1.jpg', 'inner/2.jpg', 'inner/3.jpg']);
            $this->fixture->folder("Folder Manhwa/Chapter $chapter", ['1.jpg', '2.jpg']);
        }

        $scan = $this->scan();

        $this->assertSame(['completed', 3, 3, 8, []], [$scan['status'], $scan['total'], $scan['processed'], $scan['added'], $scan['errors']]);
        $this->assertSame([
            'Folder Manhwa: Chapter 1 (2)', 'Folder Manhwa: Chapter 2 (2)', 'Folder Manhwa: Chapter 10 (2)',
            'Manga: Volume 1 (1)', 'Manga: Volume 2 (2)',
            'Zip Manhwa: Chapter 1 (3)', 'Zip Manhwa: Chapter 2 (3)', 'Zip Manhwa: Chapter 10 (3)',
        ], $this->summary());
        $this->assertSame(PartType::Folder, $this->part('Chapter 2')->getType());
        $this->assertSame(filesize($this->fixture->root . '/Manga/Manga v02 (2020).cbz'), $this->part('Manga v02 (2020).cbz')->getSize());
    }

    public function testWhatIsNotAPart(): void
    {
        $this->fixture->archive('Series/Vol 1.zip', ['1.jpg']);
        $this->fixture->file('Series/cover.jpg', MangaFixture::image());
        $this->fixture->archive('Series/Novels.zip', ['cover.jpg' => 'x', 'Vol 1.epub' => 'x']);
        $this->fixture->archive('Series/Notes.zip', ['notes.txt' => 'x']);
        $this->fixture->file('Series/Vol 2.pdf', 'x');
        $this->fixture->folder('Series/__MACOSX', ['1.jpg']);
        $this->fixture->folder('Series/.trash', ['1.jpg']);
        $this->fixture->folder('.hidden', ['1.jpg']);
        $this->fixture->archive('No series v01.cbz', ['1.jpg']);
        $this->fixture->file('Only text/a.txt', 'x');
        $outside = new MangaFixture();
        $outside->folder('Secret', ['1.jpg']);
        symlink($outside->root . '/Secret', $this->fixture->root . '/Series/Link');
        symlink($outside->root . '/Secret', $this->fixture->root . '/Linked series');

        $this->scan();
        $outside->cleanup();

        $this->assertSame(['Series: Volume 1 (1)'], $this->summary());
    }

    public function testDeeperFolders(): void
    {
        foreach (['Season 1', 'Season 2'] as $season) {
            foreach ([1, 2] as $chapter) {
                $this->fixture->folder("Seasons/$season/Chapter $chapter", ['1.jpg']);
            }
        }
        $this->fixture->folder('Inner/Chapter 7/images', ['1.jpg']);
        $this->fixture->folder('One Shot', ['1.jpg', '2.jpg']);
        $this->fixture->folder('Numbers/12', ['1.jpg']);

        $this->scan();

        $this->assertSame([
            'Inner: Chapter 7 (1)',
            'Numbers: Chapter 12 (1)',
            'One Shot: One Shot (2)',
            'Seasons: Chapter 1 (1)', 'Seasons: Chapter 2 (1)', 'Seasons: Chapter 1 (1)', 'Seasons: Chapter 2 (1)',
        ], $this->summary());
        $this->assertSame([1, 2, 3, 4], array_map(fn (string $path): int => $this->part($path)->getPosition(), [
            'Season 1/Chapter 1', 'Season 1/Chapter 2', 'Season 2/Chapter 1', 'Season 2/Chapter 2',
        ]));
    }

    public function testABrokenArchiveIsReportedAndTheScanGoesOn(): void
    {
        $this->fixture->file('A/Chapter 1.zip', 'not a zip');
        $this->fixture->archive('A/Volume 2.cbz', ['notes.txt' => 'x']);
        $this->fixture->archive('A/Chapter 3.zip', ['1.jpg']);
        $this->fixture->archive('B/Chapter 1.zip', ['1.jpg']);

        $scan = $this->scan();

        $errors = [
            ['series' => 'A', 'part' => 'Volume 2', 'error' => 'There are no images in the archive.'],
            ['series' => 'A', 'part' => 'Chapter 1', 'error' => 'The file is not a readable zip archive.'],
        ];
        $this->assertSame('completed', $scan['status']);
        $this->assertEqualsCanonicalizing($errors, $scan['errors']);
        $this->assertSame('The file is not a readable zip archive.', $this->part('Chapter 1.zip')->getError());
        $this->assertContains('B: Chapter 1 (1)', $this->summary());
        $this->assertEqualsCanonicalizing($errors, $this->scan()['errors'], 'Still told when the files did not change');

        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg', '2.jpg']);
        $this->scan();

        $this->assertNull($this->part('Chapter 1.zip')->getError());
        $this->assertSame(2, $this->part('Chapter 1.zip')->getPageCount());
    }

    public function testWhatDidNotChangeIsNotOpenedAgain(): void
    {
        $time = time() - 1000;
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
        $this->fixture->touch('A/Chapter 1.zip', $time);
        $this->fixture->folder('A/Chapter 2', ['1.jpg', '2.jpg']);
        foreach (['/1.jpg', '/2.jpg', ''] as $name) {
            $this->fixture->touch("A/Chapter 2$name", $time);
        }
        $size = filesize($this->fixture->root . '/A/Chapter 1.zip');
        $this->scan();

        // Other pages, with the same size and time
        $this->fixture->file('A/Chapter 1.zip', str_repeat('x', $size));
        $this->fixture->touch('A/Chapter 1.zip', $time);
        $scan = $this->scan();

        $this->assertSame([0, 0, []], [$scan['added'], $scan['updated'], $scan['errors']]);
        $this->assertSame(['A: Chapter 1 (1)', 'A: Chapter 2 (2)'], $this->summary());

        $this->fixture->touch('A/Chapter 1.zip', $time + 10);
        $this->fixture->file('A/Chapter 2/2.jpg', MangaFixture::image('another one'));
        $this->fixture->touch('A/Chapter 2', $time);
        $scan = $this->scan();

        $this->assertSame([0, 2, 1], [$scan['added'], $scan['updated'], count($scan['errors'])]);
        $this->assertSame(['A: Chapter 1 (0)', 'A: Chapter 2 (2)'], $this->summary());
        $this->assertEqualsCanonicalizing([
            [(string) $this->part('Chapter 1.zip')->getId(), CoverUrlGenerator::FILTERS],
            [(string) $this->part('Chapter 2')->getId(), CoverUrlGenerator::FILTERS],
        ], $this->removedCovers, 'An image written over does not change the time of its folder. Only the covers of the manga: the ids of the other bundles are the same numbers');
    }

    public function testChaptersBelowAFolderThatWasAPart(): void
    {
        $this->fixture->file('A/cover.jpg', MangaFixture::image());
        mkdir($this->fixture->root . '/A/Season 1');
        $this->scan();
        $this->assertSame(['A: A (1)'], $this->summary(), 'Nothing but the cover');

        // The time of the folder of the series does not change
        $this->fixture->archive('A/Season 1/Chapter 1.zip', ['1.jpg', '2.jpg']);
        $scan = $this->scan();

        $this->assertSame([1, 1], [$scan['added'], $scan['missing']]);
        $this->assertSame(['A: Chapter 1 (2)'], $this->summary());
    }

    public function testNewMissingAndFoundAgain(): void
    {
        foreach ([1, 3] as $chapter) {
            $this->fixture->archive("A/Chapter $chapter.zip", ['1.jpg']);
        }
        $this->fixture->folder('B/Chapter 1', ['1.jpg']);
        $this->scan();
        $first = $this->part('Chapter 1.zip');

        $this->fixture->archive('A/Chapter 2.zip', ['1.jpg']);
        rename($this->fixture->root . '/A/Chapter 1.zip', $this->fixture->root . '/away.zip');
        rename($this->fixture->root . '/B', $this->fixture->root . '/.b');
        $scan = $this->scan();

        $this->assertSame([1, 0, 2], [$scan['added'], $scan['updated'], $scan['missing']]);
        $this->assertSame(['A: Chapter 2 (1)', 'A: Chapter 3 (1)'], $this->summary());
        $this->assertTrue($first->isMissing());
        $this->assertTrue(array_find($this->series, static fn ($series): bool => $series->getPath() === 'B')->isMissing());
        $this->assertSame(0, $this->scan()['missing'], 'Told once');

        rename($this->fixture->root . '/away.zip', $this->fixture->root . '/A/Chapter 1.zip');
        rename($this->fixture->root . '/.b', $this->fixture->root . '/B');
        $scan = $this->scan();

        $this->assertSame([0, 0], [$scan['added'], $scan['missing']]);
        $this->assertSame(['A: Chapter 1 (1)', 'A: Chapter 2 (1)', 'A: Chapter 3 (1)', 'B: Chapter 1 (1)'], $this->summary());
        $this->assertSame($first, $this->part('Chapter 1.zip'), 'The same row, which has the progress of the users');
        $this->assertSame(1, $first->getPosition());
        $this->assertFalse($first->isMissing());
    }

    public function testWhatAnAdminCorrectedStays(): void
    {
        $this->fixture->archive('A/Special.zip', ['1.jpg']);
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
        $this->scan();
        $this->part('Special.zip')->setKind(PartKind::Volume)->setNumber(1.5)->setFixedPosition(1);
        $this->part('Special.zip')->getSeries()->setTitle('A better title');

        $this->fixture->archive('A/Special.zip', ['1.jpg', '2.jpg']);
        $this->fixture->archive('A/Chapter 0.zip', ['1.jpg']);
        $this->scan();

        $this->assertSame(['A better title: Volume 1.5 (2)', 'A better title: Chapter 0 (1)', 'A better title: Chapter 1 (1)'], $this->summary());
    }

    public function testNamesThatTheDatabaseDoesNotTake(): void
    {
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
        $this->fixture->archive("A/Caf\xE9 2.zip", ['1.jpg']);
        $this->fixture->archive("Caf\xE9/Chapter 1.zip", ['1.jpg']);

        $scan = $this->scan();

        $this->assertSame(['A: Chapter 1 (1)'], $this->summary());
        $this->assertCount(2, $scan['errors']);
        $this->assertNotFalse(json_encode($scan));
    }

    public function testAnEmptyFolderIsADiskThatIsNotMounted(): void
    {
        $this->assertSame('completed', $this->scan()['status'], 'Nothing yet');
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
        $this->scan();
        $this->fixture->remove('A');

        $scan = $this->scan();

        $this->assertSame(['failed', 'The folder of the library cannot be reached: its disk may not be mounted.'], [$scan['status'], $scan['error']]);
        $this->assertFalse($this->part('Chapter 1.zip')->isMissing());
        $this->assertSame('failed', $this->scan($this->library(2, '/nothing/here'))['status']);
    }

    public function testASeriesStoredBeforeTheLibrariesJoinsTheFirstOneWithItsFolder(): void
    {
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
        $this->scan();
        $series = $this->part('Chapter 1.zip')->getSeries()->setTitle('A better title');
        $this->save($gone = new Series($this->library, 'Gone'));
        foreach ([$series, $gone] as $item) {
            new \ReflectionProperty($item, 'library')->setValue($item, null);
        }
        $this->save($progress = new Progress($this->part('Chapter 1.zip'), new User())->read(3));
        $second = new MangaFixture();
        $second->archive('A/Chapter 1.zip', ['1.jpg', '2.jpg']);

        $scan = $this->scan();
        $other = $this->scan($this->library(2, $second->root));
        $second->cleanup();

        $this->assertSame([0, 0, 0], [$scan['added'], $scan['updated'], $scan['missing']]);
        $this->assertSame($this->library, $series->getLibrary());
        $this->assertSame([$progress], array_values($this->progress));
        $this->assertSame($series, $progress->getPart()->getSeries(), 'The same rows, which the progress and the links hang on');
        $this->assertSame([null, false], [$gone->getLibrary(), $gone->isMissing()], 'Its folder may be in a library to come');

        $this->assertSame(1, $other['added'], 'The other library has its own');
        $this->assertSame(['A better title: Chapter 1 (1)', 'A: Chapter 1 (2)'], $this->summary());
    }

    public function testAnotherFolderWithTheSameNameDoesNotTakeASeriesStoredBeforeTheLibraries(): void
    {
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
        $this->scan();
        $series = $this->part('Chapter 1.zip')->getSeries();
        new \ReflectionProperty($series, 'library')->setValue($series, null);
        $second = new MangaFixture();
        $second->file('A/A novel.epub', 'x');
        $third = new MangaFixture();
        $third->archive('A/Volume 9.cbz', ['1.jpg']);

        $this->scan($this->library(2, $second->root));
        $scan = $this->scan($this->library(3, $third->root));
        $second->cleanup();
        $third->cleanup();

        $this->assertSame([null, false], [$series->getLibrary(), $series->isMissing()]);
        $this->assertSame(1, $scan['added'], 'A series of its own');
        $this->scan();
        $this->assertSame($this->library, $series->getLibrary());
    }

    public function testALibraryDeletedDuringItsScan(): void
    {
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
        unset($this->libraries[1]);

        $scan = $this->scan();

        $this->assertSame(['failed', 'The library was deleted.'], [$scan['status'], $scan['error']], 'The command goes on with the next one');
        $this->assertSame([], $this->series);
    }

    public function testAScanLeavesTheOtherLibrariesAlone(): void
    {
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
        $this->scan();
        $second = new MangaFixture();
        $second->archive('B/Chapter 1.zip', ['1.jpg']);

        $scan = $this->scan($this->library(2, $second->root));
        $second->remove('B');
        $failed = $this->scan($this->library(2));
        $second->cleanup();

        $this->assertSame([1, 0], [$scan['added'], $scan['missing']]);
        $this->assertSame(['A: Chapter 1 (1)', 'B: Chapter 1 (1)'], $this->summary());
        $this->assertSame('failed', $failed['status']);
        $this->assertSame('completed', $this->scanProgress->of($this->library)->get()['status'], 'Each library has its own state');
    }

    public function testTheStateOfTheScan(): void
    {
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
        $progress = $this->scanProgress->of($this->library);
        $queued = $progress->queue();
        $this->assertTrue($progress->isActive());
        $this->assertFalse($this->scanProgress->of($this->library(2))->isActive());

        $scan = $this->scan();

        $this->assertSame($queued['id'], $scan['id'], 'The scan that was waiting');
        $this->assertSame($scan, $progress->get());
        $this->assertFalse($progress->isActive());
        $this->assertNotSame($scan['id'], $this->scan()['id']);
    }

    /**
     * @return array<string, mixed>
     */
    private function scan(?Library $library = null): array
    {
        clearstatcache();
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('remove')->willReturnCallback(function (array $paths, array $filters): void {
            $this->removedCovers[] = [...$paths, $filters];
        });

        return new MangaScanner(
            new MangaFolder(),
            new PartFinder(),
            $this->seriesRepository(),
            $this->partRepository(),
            $this->entityManager(),
            new PartCache($cacheManager, new ArrayAdapter()),
            $this->scanProgress,
        )->scan($library ?? $this->library);
    }

    private function part(string $path): Part
    {
        return array_find($this->parts, static fn (Part $part): bool => $part->getPath() === $path) ?? $this->fail("No part $path");
    }

    /**
     * @return list<string> the parts that are there, by series and in their order: "Series: Chapter 1 (pages)"
     */
    private function summary(): array
    {
        $lines = [];
        $series = $this->series;
        usort($series, static fn ($a, $b): int => $a->getPath() <=> $b->getPath());
        foreach ($series as $item) {
            foreach ($this->partRepository()->findBySeries($item) as $part) {
                $lines[] = sprintf('%s: %s (%d)', $item->getTitle(), $part->getLabel(), $part->getPageCount());
            }
        }

        return $lines;
    }
}
