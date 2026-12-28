<?php

namespace App\Tests\MangaBundle\Service\Items;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Exception\LibraryConflictException;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\ItemSelection;
use App\MangaBundle\Service\Ignore\IgnoreEditor;
use App\MangaBundle\Service\Items\ItemDisk;
use App\MangaBundle\Service\Items\ItemIgnorer;
use App\MangaBundle\Service\Items\ItemRemover;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\PartFinder;
use App\MangaBundle\Service\ScanProgress;
use App\Tests\MangaBundle\MangaDatabaseTrait;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * "Ignore", "Restore" and "Delete" on a real folder: what they do on the disk, and in the tables with the scan of the
 * series that follows.
 */
class ItemsTest extends TestCase
{
    use MangaDatabaseTrait;

    private MangaFixture $fixture;
    private ScanProgress $scanProgress;
    private User $user;

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
        $this->library(1, $this->fixture->root);
        $this->scanProgress = new ScanProgress(new ArrayAdapter());
        $this->user = new User();
        foreach (['A/Chapter 1.zip', 'A/Chapter 2.zip', 'A/Season 2/Part 1/Chapter 3.zip', 'B/Chapter 1.zip', 'B/Chapter 2.zip'] as $archive) {
            $this->fixture->archive($archive, ['1.jpg']);
        }
        $this->fixture->folder('A/Chapter 4', ['1.jpg', '2.jpg']);
        $this->fixture->file('A/Chapter 4/notes.txt', 'x');
        $this->scan();
        foreach ($this->parts as $part) {
            $this->save(new Progress($part, $this->user)->read(1));
        }
    }

    protected function tearDown(): void
    {
        foreach (['', '/A', '/A/Chapter 4', '/B'] as $folder) {
            @chmod($this->fixture->root . $folder, 0777);
        }
        $this->fixture->cleanup();
    }

    public function testIgnoreAndRestore(): void
    {
        $part = $this->part('A/Chapter 1.zip');
        $series = $this->find('B');

        $this->assertSame(['series' => 1, 'parts' => 1], $this->ignorer()->ignore($this->select(series: ['B'], parts: ['A/Chapter 1.zip', 'B/Chapter 1.zip'])), 'A part of a series that is chosen too is not counted');

        $this->assertStringEqualsFile($this->fixture->root . '/.mangaignore', "/B\n");
        $this->assertStringEqualsFile($this->fixture->root . '/A/.mangaignore', "/Chapter\\ 1.zip\n");
        $this->assertSame([DiskState::Ignored, DiskState::Ignored, DiskState::Present], [$part->getState(), $series->getState(), $this->find('A')->getState()]);
        $this->assertSame(1, $this->part('A/Chapter 2.zip')->getPosition());
        $this->assertCount(6, $this->progress);

        $this->assertSame(2, $this->ignorer()->restore($this->library(), ['B', 'A/Chapter 1.zip']));

        $this->assertSame([DiskState::Present, DiskState::Present, DiskState::Present], [$part->getState(), $series->getState(), $this->part('B/Chapter 2.zip')->getState()]);
        $this->assertSame([1, 2], [$part->getPosition(), $this->part('A/Chapter 2.zip')->getPosition()]);
        $this->assertCount(6, $this->progress);
        $this->assertSame([], glob($this->fixture->root . '/{,*/}.mangaignore', GLOB_BRACE));
    }

    /**
     * @return iterable<string, array{string, string}> a folder of images, and the archive that came in it later
     */
    public static function foldersThatWereAPart(): iterable
    {
        yield 'the folder of the series' => ['One shot', 'One shot/Volume 1.cbz'];
        yield 'a folder inside it' => ['One shot/Extra', 'One shot/Extra/Side 1.cbz'];
    }

    /**
     * The folder is there and the part is not: what it holds now is another part.
     */
    #[DataProvider('foldersThatWereAPart')]
    public function testAMissingPartTakesOnlyItsRow(string $folder, string $archive): void
    {
        foreach ([true, false] as $files) {
            $this->fixture->folder($folder, ['cover.jpg']);
            $this->fixture->archive('One shot/Season 1/Chapter 1.zip', ['1.jpg']);
            $this->fixture->remove('One shot/Season 1');
            $this->scan();
            $this->fixture->archive($archive, ['1.jpg']);
            $this->scan();
            $this->assertSame([DiskState::Missing, DiskState::Present], [$this->part($folder)->getState(), $this->part($archive)->getState()]);
            $disk = $this->onDisk();

            $this->remover()->remove($this->select(parts: [$folder, 'A/Chapter 1.zip']), $files);

            $this->assertSame([], array_values(array_diff($disk, $this->onDisk(), ['A/Chapter 1.zip'])), 'Nothing of the other parts goes');
            $this->assertFileDoesNotExist($this->fixture->root . '/.mangaignore');
            $this->assertFileDoesNotExist($this->fixture->root . '/One shot/.mangaignore');
            $this->assertNotContains($folder, $this->paths());
            $this->assertTrue($this->part($archive)->isPresent());
            $this->fixture->remove('One shot');
            $this->fixture->remove('A/.mangaignore');
            $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
            $this->scan();
            $this->remover()->remove($this->select(series: ['One shot']), false);
        }
    }

    public function testAMissingSeriesTakesOnlyItsRows(): void
    {
        foreach (['B/Chapter 1.zip', 'B/Chapter 2.zip'] as $archive) {
            $this->fixture->remove($archive);
        }
        $this->fixture->file('B/notes.txt', 'x');
        $this->scan();
        $this->assertSame(DiskState::Missing, $this->find('B')->getState());

        $this->remover()->remove($this->select(series: ['A', 'B']), true);

        $this->assertSame(['B', 'B/notes.txt'], $this->onDisk(), 'The one that is there goes with its folder');
        $this->assertSame([], $this->series);
    }

    /**
     * Between the last scan and now, a folder of images got an archive.
     */
    #[DataProvider('foldersThatWereAPart')]
    public function testAFolderThatIsNotThePartAnyMoreIsRefused(string $folder, string $archive): void
    {
        $this->fixture->folder($folder, ['cover.jpg']);
        $this->scan();
        $this->fixture->archive($archive, ['1.jpg']);
        $disk = $this->onDisk();
        $items = $this->select(parts: [$folder]);

        foreach ([fn () => $this->remover()->remove($items, true), fn () => $this->remover()->remove($items, false), fn () => $this->ignorer()->ignore($items)] as $action) {
            $this->assertRefused(sprintf('"%s" changed on the disk since the last scan: scan the library first.', $folder), $action);
            $this->assertSame($disk, $this->onDisk());
            $this->assertContains($folder, $this->paths());
        }
    }

    public function testOnlyTheImagesOfAFolderGo(): void
    {
        $this->fixture->folder('A/Chapter 5', ['1.jpg']);
        $this->fixture->folder('One shot', ['1.jpg', '2.jpg']);
        $this->scan();

        $this->remover()->remove($this->select(parts: ['A/Chapter 4', 'A/Chapter 5', 'One shot']), true);

        $this->assertSame(['A/Chapter 4', 'A/Chapter 4/notes.txt'], array_values(array_filter($this->onDisk(), static fn (string $path): bool => preg_match('~^(A/Chapter [45]|One shot)~', $path) === 1)), 'Another file stays, with its folder');
        $this->assertCount(2, $this->series, 'The one shot has nothing left');
    }

    public function testASeriesWithPartsTheScanHasNotSeenIsRefused(): void
    {
        $this->fixture->archive('B/Novels.zip', ['cover.jpg' => 'x', 'Volume 1.epub' => 'x']);
        $this->fixture->archive('B/Chapter 3.zip', ['1.jpg']);
        $items = $this->select(series: ['A', 'B']);

        $this->assertRefused('"B" changed on the disk since the last scan: scan the library first.', fn () => $this->remover()->remove($items, true));
        $this->assertFileExists($this->fixture->root . '/B/Chapter 1.zip');
        $this->assertSame(['B/Chapter 1.zip', 'B/Chapter 2.zip'], $this->paths(), 'The other series is deleted, and this one waits for a scan');
        $this->assertRefused('scan the library first', fn () => $this->remover()->remove($this->select(series: ['B']), true));
        $this->scan();

        $this->remover()->remove($this->select(series: ['B']), true);
        $this->assertSame([], $this->onDisk(), 'An archive that is not a part does not stop it');
    }

    /**
     * The scan would not look inside: nothing says what has come there since.
     */
    public function testASeriesThatARuleCoversSinceTheScanIsRefused(): void
    {
        $this->fixture->archive('B/Chapter 3.zip', ['1.jpg']);
        $this->fixture->file('.mangaignore', 'B');

        $this->assertRefused('"B" changed on the disk since the last scan', fn () => $this->remover()->remove($this->select(series: ['B']), true));

        $this->assertFileExists($this->fixture->root . '/B/Chapter 3.zip');
    }

    public function testWhatIsGoneIsNotIgnored(): void
    {
        $this->fixture->remove('A/Chapter 1.zip');
        $this->scan();

        $this->assertSame(['series' => 0, 'parts' => 1], $this->ignorer()->ignore($this->select(parts: ['A/Chapter 1.zip', 'A/Chapter 2.zip'])));

        $this->assertStringEqualsFile($this->fixture->root . '/A/.mangaignore', "/Chapter\\ 2.zip\n");
        $this->assertSame(DiskState::Missing, $this->part('A/Chapter 1.zip')->getState(), 'It keeps its row, and the progress');
    }

    public function testRestoringASeriesTheSiteHasNeverSeen(): void
    {
        $this->fixture->archive('New/Chapter 1.zip', ['1.jpg']);
        $this->fixture->file('.mangaignore', 'New');
        $this->scan();
        $this->assertCount(2, $this->series);

        $this->ignorer()->restore($this->library(), ['New']);

        $this->assertTrue($this->part('New/Chapter 1.zip')->isPresent());
    }

    public function testTheOneShotOfASeriesIsIgnoredWithIt(): void
    {
        $this->fixture->folder('One shot', ['1.jpg']);
        $this->scan();

        $this->ignorer()->ignore($this->select(parts: ['One shot']));

        $this->assertStringEqualsFile($this->fixture->root . '/.mangaignore', "/One\\ shot\n", 'No rule says the folder it is in');
        $this->assertSame(DiskState::Ignored, $this->find('One shot')->getState());
    }

    public function testAFolderThatCannotBeWrittenChangesNothing(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('root writes everywhere');
        }
        chmod($this->fixture->root . '/A', 0555);
        $items = $this->select(parts: ['A/Chapter 1.zip']);

        foreach ([fn () => $this->ignorer()->ignore($items), fn () => $this->remover()->remove($items, false)] as $action) {
            $this->assertRefused('The site cannot write the file "A/.mangaignore"', $action);
        }
        $this->assertTrue($this->part('A/Chapter 1.zip')->isPresent());
        $this->assertCount(6, $this->progress);

        chmod($this->fixture->root . '/A/Chapter 4', 0555);
        chmod($this->fixture->root, 0555);
        $this->assertRefused('The site could not delete "B", "A/Chapter 1.zip", "A/Chapter 4" from the disk, or not all of it.', fn () => $this->remover()->remove($this->select(series: ['B'], parts: ['A/Chapter 1.zip', 'A/Chapter 4']), true));
        $this->assertFileExists($this->fixture->root . '/B/Chapter 1.zip', 'Nothing inside goes before the folder is refused');
        $this->assertCount(6, array_filter($this->parts, static fn (Part $part): bool => $part->isPresent()));
    }

    public function testWhatARemovalWouldTake(): void
    {
        $this->save(new Progress($this->part('B/Chapter 1.zip'), new User())->read(1));
        $this->fixture->remove('B/Chapter 2.zip');
        $this->scan();

        $removal = $this->remover()->describe($this->select(series: ['B'], parts: ['A/Chapter 1.zip', 'B/Chapter 1.zip']));

        $size = $this->part('A/Chapter 1.zip')->getSize() + $this->part('B/Chapter 1.zip')->getSize();
        $this->assertSame(['series' => 1, 'parts' => 3, 'missing' => 1, 'size' => $size, 'users' => 2, 'other_files' => 0], $removal);
    }

    public function testWhatElseIsInTheFolderOfASeries(): void
    {
        $this->fixture->file('A/cover.jpg', MangaFixture::image());
        $this->fixture->file('A/Season 2/info.txt', 'x');
        $this->fixture->file('A/Artbook/deep/1.pdf', 'x');
        $this->fixture->file('A/Artbook/2.pdf', 'x');
        $this->ignorer()->ignore($this->select(parts: ['A/Chapter 1.zip']));

        $removal = $this->remover()->describe($this->select(series: ['A'], parts: ['B/Chapter 1.zip']));

        $this->assertSame([5, 4], [$removal['parts'], $removal['other_files']], 'With the ignored part. The cover, the two texts and the folder "Artbook"; not the .mangaignore, nor the pages');
        $this->assertSame(0, $this->remover()->describe($this->select(parts: ['A/Chapter 4']))['other_files']);
    }

    public function testRemoveKeepsTheFilesAndIgnoresThem(): void
    {
        $this->fixture->remove('A/Chapter 2.zip');
        $this->scan();
        $ids = [$this->part('A/Chapter 1.zip')->getId(), $this->find('B')->getId()];

        $this->assertSame(['series' => 1, 'parts' => 2], $this->remover()->remove($this->select(series: ['B'], parts: ['A/Chapter 1.zip', 'A/Chapter 2.zip']), false));

        $this->assertSame(['A/Chapter 4', 'A/Season 2/Part 1/Chapter 3.zip'], $this->paths());
        $this->assertCount(1, $this->series);
        $this->assertCount(2, $this->progress);
        $this->assertStringEqualsFile($this->fixture->root . '/A/.mangaignore', "/Chapter\\ 1.zip\n", 'Nothing for the one that is gone');
        $this->assertStringEqualsFile($this->fixture->root . '/.mangaignore', "/B\n");
        $this->assertFileExists($this->fixture->root . '/B/Chapter 1.zip');
        foreach ([(string) $ids[0], 'parts/' . $ids[0], 'series/' . $ids[1]] as $cover) {
            $this->assertContains($cover, array_merge(...array_map(static fn (array $call): array => array_filter($call, is_string(...)), $this->removedCovers)));
        }

        $scan = $this->scan();
        $this->assertSame([0, 0], [$scan['added'], $scan['missing']], 'The next scan does not add them again');
        $this->assertSame(['A/Chapter 4', 'A/Season 2/Part 1/Chapter 3.zip'], $this->paths());
    }

    public function testRemoveWithTheFiles(): void
    {
        $this->assertSame(['series' => 1, 'parts' => 2], $this->remover()->remove($this->select(series: ['B'], parts: ['A/Season 2/Part 1/Chapter 3.zip', 'A/Chapter 4']), true));

        $this->assertSame(['A/Chapter 1.zip', 'A/Chapter 2.zip'], $this->paths());
        $this->assertSame([1, 2], [$this->part('A/Chapter 1.zip')->getPosition(), $this->part('A/Chapter 2.zip')->getPosition()]);
        $this->assertSame(['A', 'A/Chapter 1.zip', 'A/Chapter 2.zip', 'A/Chapter 4', 'A/Chapter 4/notes.txt'], $this->onDisk(), 'With the folders that are left empty, and no .mangaignore');
        $this->assertCount(2, $this->progress);
    }

    public function testTheFolderOfASeriesStaysWhenItsLastPartGoes(): void
    {
        $this->fixture->file('B/cover.txt', 'x');

        $this->remover()->remove($this->select(parts: ['B/Chapter 1.zip', 'B/Chapter 2.zip']), true);

        $this->assertDirectoryExists($this->fixture->root . '/B');
        $this->assertCount(1, $this->series, 'The series has nothing left to show');
    }

    public function testNothingIsDeletedThroughALink(): void
    {
        $outside = new MangaFixture();
        $outside->archive('Season 2/Part 1/Chapter 3.zip', ['1.jpg']);
        $outside->archive('B/Chapter 1.zip', ['1.jpg']);
        // Folders that became links since the scan
        $this->fixture->remove('A/Season 2');
        symlink($outside->root . '/Season 2', $this->fixture->root . '/A/Season 2');
        $this->fixture->remove('B');
        symlink($outside->root . '/B', $this->fixture->root . '/B');
        $this->fixture->archive('C/Chapter 1.zip', ['1.jpg']);
        $this->scan();
        // Back as they were: the tables do not know of the links
        array_walk($this->parts, static fn (Part $part) => $part->setState(DiskState::Present));
        array_walk($this->series, static fn (Series $series) => $series->setState(DiskState::Present));
        // A link inside the folder of a series goes, and not what it leads to
        symlink($outside->root . '/B', $this->fixture->root . '/C/link');

        $this->assertRefused('"B", "A/Season 2/Part 1/Chapter 3.zip" changed on the disk since the last scan: scan the library first.', fn () => $this->remover()->remove($this->select(series: ['B', 'C'], parts: ['A/Season 2/Part 1/Chapter 3.zip', 'A/Chapter 1.zip']), true));

        $this->assertFileExists($outside->root . '/Season 2/Part 1/Chapter 3.zip');
        $this->assertFileExists($outside->root . '/B/Chapter 1.zip');
        $outside->cleanup();
        $this->assertFileDoesNotExist($this->fixture->root . '/C');
        $this->assertSame(['A/Chapter 2.zip', 'A/Chapter 4', 'A/Season 2/Part 1/Chapter 3.zip', 'B/Chapter 1.zip', 'B/Chapter 2.zip'], $this->paths(), 'The others are removed, and these keep their rows');
    }

    public function testNothingWhileAScanWaitsOrRuns(): void
    {
        $items = $this->select(series: ['B'], parts: ['A/Chapter 1.zip']);
        foreach (['queue', 'start'] as $step) {
            $this->scanProgress->of($this->library())->$step();
            foreach ([fn () => $this->remover()->remove($items, true), fn () => $this->ignorer()->ignore($items), fn () => $this->ignorer()->restore($this->library(), ['B'])] as $action) {
                try {
                    $action();
                    $this->fail("Not refused after $step()");
                } catch (LibraryConflictException $e) {
                    $this->assertSame(Response::HTTP_CONFLICT, $e->getStatusCode());
                }
            }
        }
        $this->assertCount(6, $this->paths());
        $this->assertFileExists($this->fixture->root . '/B/Chapter 1.zip');
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function mountPoints(): iterable
    {
        yield 'no folder' => [false];
        yield 'an empty folder' => [true];
    }

    #[DataProvider('mountPoints')]
    public function testADiskThatIsNotMounted(bool $isThere): void
    {
        $this->ignorer()->ignore($this->select(parts: ['A/Chapter 1.zip']));
        $items = $this->select(series: ['B'], parts: ['A/Chapter 2.zip']);
        rename($this->fixture->root, $this->fixture->root . '-away');
        $isThere && mkdir($this->fixture->root);

        try {
            foreach ([fn () => $this->remover()->remove($items, true), fn () => $this->remover()->remove($items, false), fn () => $this->ignorer()->ignore($items), fn () => $this->ignorer()->restore($this->library(), ['A/Chapter 1.zip'])] as $index => $action) {
                try {
                    $action();
                    $this->fail("Nothing can be said of what is on the disk: $index");
                } catch (MangaException $e) {
                    $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $e->getStatusCode());
                }
            }
        } finally {
            $isThere && rmdir($this->fixture->root);
            rename($this->fixture->root . '-away', $this->fixture->root);
        }
        $this->assertCount(2, $this->series);
        $this->assertCount(6, $this->progress);
    }

    private function assertRefused(string $message, callable $action): void
    {
        try {
            $action();
            $this->fail('Not refused');
        } catch (MangaException $e) {
            $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getStatusCode());
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * @param list<string> $series
     * @param list<string> $parts  from the folder of the library
     */
    private function select(array $series = [], array $parts = []): ItemSelection
    {
        return new ItemSelection($this->library(), array_map($this->find(...), $series), array_map($this->part(...), $parts));
    }

    private function editor(): IgnoreEditor
    {
        return new IgnoreEditor(new MangaFolder(), new LockFactory(new InMemoryStore()));
    }

    private function disk(): ItemDisk
    {
        return new ItemDisk(new MangaFolder(), new PartFinder(), $this->partRepository());
    }

    private function ignorer(): ItemIgnorer
    {
        return new ItemIgnorer($this->disk(), $this->editor(), $this->scanner($this->scanProgress), $this->scanProgress);
    }

    private function remover(): ItemRemover
    {
        return new ItemRemover($this->disk(), $this->editor(), $this->rowRemover(), $this->scanner($this->scanProgress), $this->scanProgress, $this->partRepository(), $this->progressRepository(), $this->entityManager());
    }

    /**
     * @return array<string, mixed>
     */
    private function scan(): array
    {
        clearstatcache();

        return $this->scanner(new ScanProgress(new ArrayAdapter()))->scan($this->library());
    }

    private function find(string $path): Series
    {
        return array_find($this->series, static fn (Series $series): bool => $series->getPath() === $path) ?? $this->fail("No series $path");
    }

    private function part(string $path): Part
    {
        return array_find($this->parts, static fn (Part $part): bool => ItemSelection::pathOf($part) === $path) ?? $this->fail("No part $path");
    }

    /**
     * @return list<string> of every part, from the folder of the library
     */
    private function paths(): array
    {
        $paths = array_map(ItemSelection::pathOf(...), $this->parts);
        sort($paths, SORT_STRING);

        return $paths;
    }

    /**
     * @return list<string>
     */
    private function onDisk(): array
    {
        $paths = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->fixture->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $file) {
            $paths[] = substr($file->getPathname(), strlen($this->fixture->root) + 1);
        }
        sort($paths, SORT_STRING);

        return $paths;
    }
}
