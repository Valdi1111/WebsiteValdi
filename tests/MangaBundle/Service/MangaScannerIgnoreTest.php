<?php

namespace App\Tests\MangaBundle\Service;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Service\Ignore\IgnoredItems;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\PartFinder;
use App\MangaBundle\Service\ScanProgress;
use App\Tests\MangaBundle\MangaDatabaseTrait;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * What a scan does with the .mangaignore files, wherever they are, and the lists of what is ignored.
 */
class MangaScannerIgnoreTest extends TestCase
{
    use MangaDatabaseTrait;

    private MangaFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
        $this->library(1, $this->fixture->root);
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testTheFileOfEachFolder(): void
    {
        foreach (['A/Chapter 1.zip', 'A/Chapter 1.5.zip', 'A/Season 2/Chapter 1.zip', 'A/Season 3/Chapter 1.zip', 'B/Chapter 1.zip', 'B/Extras/Chapter 2.zip', 'C/Chapter 1.zip', 'D/Chapter 1.5.zip', '12/Season 1/Chapter 3.zip', '12/Season 1/Chapter 4.zip'] as $archive) {
            $this->fixture->archive($archive, ['1.jpg']);
        }
        $this->fixture->file('.mangaignore', "/C\nExtras/\n");
        $this->fixture->file('A/.mangaignore', "# Notices of a delay\n*.5*\n");
        $this->fixture->file('A/Season 2/.mangaignore', '');
        // It cannot bring back what the one of the library ignores
        $this->fixture->file('B/.mangaignore', "!Extras/\n");
        $this->fixture->file('12/Season 1/.mangaignore', '/Chapter 3.zip');

        $scan = $this->scan();

        $this->assertSame(['completed', []], [$scan['status'], $scan['errors']]);
        $this->assertSame(['12/Season 1/Chapter 4.zip', 'A/Chapter 1.zip', 'A/Season 3/Chapter 1.zip', 'B/Chapter 1.zip', 'D/Chapter 1.5.zip'], $this->paths(DiskState::Present));

        $items = new IgnoredItems(new MangaFolder(), new PartFinder());
        $this->assertSame([['path' => 'C', 'name' => 'C', 'rule' => '/C', 'file' => '.mangaignore']], $items->ofLibrary($this->library()));
        $this->assertSame([
            ['path' => 'A/Chapter 1.5.zip', 'name' => 'Chapter 1.5.zip', 'rule' => '*.5*', 'file' => 'A/.mangaignore'],
            ['path' => 'A/Season 2', 'name' => 'Season 2', 'rule' => null, 'file' => 'A/Season 2/.mangaignore'],
        ], $items->ofSeries($this->find('A')), 'Not what is inside the ignored folder');
        $this->assertSame([['path' => 'B/Extras', 'name' => 'Extras', 'rule' => 'Extras/', 'file' => '.mangaignore']], $items->ofSeries($this->find('B')));
        $this->assertSame(['12/Season 1/Chapter 3.zip'], array_column($items->ofSeries($this->find('12')), 'path'));
    }

    public function testAnEmptyFileInTheFolderOfTheLibraryIgnoresAllOfIt(): void
    {
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
        $this->scan();
        $this->fixture->file('.mangaignore', "\n");

        $this->assertSame(['completed', 0], [$this->scan()['status'], $this->scan()['missing']]);

        $this->assertSame([DiskState::Ignored, ['A/Chapter 1.zip']], [$this->find('A')->getState(), $this->paths(DiskState::Ignored)]);
        $this->assertSame([['path' => 'A', 'name' => 'A', 'rule' => null, 'file' => '.mangaignore']], new IgnoredItems(new MangaFolder(), new PartFinder())->ofLibrary($this->library()));
    }

    public function testOnlyCommentsAreNoRule(): void
    {
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
        $this->fixture->file('A/.mangaignore', "# Chapter 1.zip\n");

        $this->scan();

        $this->assertSame(['A/Chapter 1.zip'], $this->paths(DiskState::Present));
    }

    /**
     * A cover next to the volumes is not a part, and does not become one because the volumes are ignored.
     */
    public function testTheImagesNextToWhatIsIgnored(): void
    {
        $this->fixture->file('A/cover.jpg', MangaFixture::image());
        $this->fixture->archive('A/v01.cbz', ['1.jpg']);
        $this->fixture->file('A/.mangaignore', '*.cbz');
        $this->fixture->file('B/cover.jpg', MangaFixture::image());
        $this->fixture->folder('B/Season 1/Chapter 1', ['1.jpg']);
        $this->fixture->file('B/Season 1/.mangaignore', '');
        $this->fixture->file('C/cover.jpg', MangaFixture::image());
        $this->fixture->archive('C/Season 1/Chapter 1.zip', ['1.jpg']);
        $this->fixture->file('C/Season 1/.mangaignore', 'Chapter*');
        // A folder that would have no part changes nothing
        $this->fixture->file('D/1.jpg', MangaFixture::image());
        $this->fixture->file('D/notes/a.txt', 'x');
        $this->fixture->file('D/.mangaignore', 'notes');

        $this->scan();

        $this->assertSame(['D'], $this->paths(DiskState::Present));
    }

    public function testAnIgnoredPartKeepsItsRowUntilItsFileIsGone(): void
    {
        foreach ([1, 1.5, 2] as $chapter) {
            $this->fixture->archive("A/Chapter $chapter.zip", ['1.jpg']);
        }
        $this->scan();
        $notice = $this->part('Chapter 1.5.zip');
        $this->save($progress = new Progress($notice, new User())->read(1));
        $this->fixture->file('A/.mangaignore', '*.5*');

        $this->assertSame(0, $this->scan()['missing'], 'It is not missing');
        $this->assertSame(DiskState::Ignored, $notice->getState());
        $this->assertSame([$notice->getId() => $progress], $this->progress);
        $this->assertSame([1, 2], [$this->part('Chapter 1.zip')->getPosition(), $this->part('Chapter 2.zip')->getPosition()], 'Without holes');

        $this->fixture->remove('A/.mangaignore');
        $this->scan();
        $this->assertSame([DiskState::Present, 2], [$notice->getState(), $notice->getPosition()]);

        $this->fixture->file('A/.mangaignore', '*.5*');
        $this->scan();
        $this->fixture->remove('A/Chapter 1.5.zip');
        $this->scan();
        $this->assertSame([DiskState::Missing, 3], [$notice->getState(), $notice->getPosition()], 'A user has a progress in it');
        $this->assertSame([$notice->getId() => $progress], $this->progress);

        $this->progress = [];
        $notice->setState(DiskState::Ignored);
        $this->scan();
        $this->assertNotContains($notice, $this->parts, 'Nobody has');
    }

    /**
     * Another folder with the same name on the mount point, and nothing else of the disk.
     */
    public function testADiskThatIsOnlyPartlyThere(): void
    {
        foreach (['A/Chapter 1.zip', 'A/Chapter 2.zip', 'B/Chapter 1.zip', 'C/Chapter 1.zip'] as $archive) {
            $this->fixture->archive($archive, ['1.jpg']);
        }
        $this->scan();
        foreach ([['A', 'Chapter 1.zip'], ['A', 'Chapter 2.zip'], ['B', 'Chapter 1.zip']] as [$series, $path]) {
            $this->save(new Progress(array_find($this->parts, static fn (Part $part): bool => $part->getSeries()->getPath() === $series && $part->getPath() === $path), new User())->read(1));
        }
        $this->fixture->file('.mangaignore', "/B\n/C\n");
        $this->fixture->file('A/.mangaignore', '/Chapter\ 2.zip');
        $this->scan();
        $this->assertSame(['A/Chapter 2.zip', 'B/Chapter 1.zip', 'C/Chapter 1.zip'], $this->paths(DiskState::Ignored));
        rename($this->fixture->root, $this->fixture->root . '-away');
        mkdir($this->fixture->root . '/A', recursive: true);

        $this->scan();
        $this->fixture->cleanup();
        rename($this->fixture->root . '-away', $this->fixture->root);
        $this->assertCount(3, $this->progress);
        $this->assertSame([DiskState::Missing, ['A/Chapter 1.zip', 'A/Chapter 2.zip', 'B/Chapter 1.zip']], [$this->find('B')->getState(), $this->paths(DiskState::Missing)], 'Only the one nobody has read is removed');

        $this->scan();
        $this->assertSame([['A/Chapter 1.zip'], ['A/Chapter 2.zip'], DiskState::Ignored], [$this->paths(DiskState::Present), $this->paths(DiskState::Ignored), $this->find('B')->getState()], 'As they were');
        $this->fixture->remove('.mangaignore');
        $this->scan();
        $this->assertCount(3, $this->progress);
        $this->assertSame(['A/Chapter 1.zip', 'B/Chapter 1.zip', 'C/Chapter 1.zip'], $this->paths(DiskState::Present));
    }

    public function testAnIgnoredSeries(): void
    {
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
        $this->fixture->archive('A/Chapter 2.zip', ['1.jpg']);
        $this->fixture->archive('B/Chapter 1.zip', ['1.jpg']);
        $this->scan();
        $series = $this->find('A');
        $this->fixture->remove('A/Chapter 2.zip');
        $this->scan();
        $this->fixture->file('.mangaignore', '/A');

        $this->scan();
        $this->assertSame(DiskState::Ignored, $series->getState());
        $this->assertSame([DiskState::Ignored, DiskState::Missing], [$this->part('Chapter 1.zip')->getState(), $this->part('Chapter 2.zip')->getState()]);

        $this->fixture->remove('.mangaignore');
        $this->scan();
        $this->assertSame([DiskState::Present, DiskState::Present], [$series->getState(), $this->part('Chapter 1.zip')->getState()]);

        $this->fixture->file('.mangaignore', '/A');
        $this->scan();
        $this->fixture->remove('A');
        $this->scan();
        $this->assertSame(['B'], array_values(array_map(static fn (Series $item): string => $item->getPath(), $this->series)));
        $this->assertCount(1, $this->parts);
    }

    public function testASeriesWithAllItsPartsIgnoredIsNotMissing(): void
    {
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
        $this->scan();
        $this->fixture->file('A/.mangaignore', '/Chapter\ 1.zip');

        $this->scan();

        $this->assertSame(DiskState::Present, $this->find('A')->getState(), 'Its page lists what is ignored, and restores it');
    }

    public function testALinkIsNotAFileOfRules(): void
    {
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
        symlink('/dev/null', $this->fixture->root . '/A/.mangaignore');

        $this->scan();

        $this->assertSame(['A/Chapter 1.zip'], $this->paths(DiskState::Present));
    }

    public function testRulesThatCannotBeRead(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('root reads every file');
        }
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg']);
        $this->fixture->archive('B/Chapter 1.zip', ['1.jpg']);
        $this->scan();
        chmod($this->fixture->file('A/.mangaignore', ''), 0);

        $scan = $this->scan();

        $this->assertSame([['series' => 'A', 'part' => null, 'error' => 'The file "A/.mangaignore" cannot be read.']], $scan['errors']);
        $this->assertSame(['A/Chapter 1.zip', 'B/Chapter 1.zip'], $this->paths(DiskState::Present), 'The series stays as it was');

        chmod($this->fixture->file('.mangaignore', ''), 0);
        $this->assertSame(['failed', 'The file ".mangaignore" cannot be read.'], [$this->scan()['status'], $this->scan()['error']]);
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
        return array_find($this->parts, static fn (Part $part): bool => $part->getPath() === $path) ?? $this->fail("No part $path");
    }

    /**
     * @return list<string> of the parts, from the folder of the library
     */
    private function paths(DiskState $state): array
    {
        $paths = array_map(static fn (Part $part): string => rtrim($part->getSeries()->getPath() . '/' . $part->getPath(), '/'), array_filter($this->parts, static fn (Part $part): bool => $part->getState() === $state));
        sort($paths, SORT_STRING);

        return $paths;
    }
}
