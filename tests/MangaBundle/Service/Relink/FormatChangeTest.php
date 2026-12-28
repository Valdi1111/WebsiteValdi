<?php

namespace App\Tests\MangaBundle\Service\Relink;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Service\ScanProgress;
use App\Tests\MangaBundle\MangaDatabaseTrait;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * A part that only changes format on the disk goes on with its row: the scan follows it.
 */
class FormatChangeTest extends TestCase
{
    use MangaDatabaseTrait;

    private MangaFixture $fixture;
    private User $user;
    private User $other;

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
        $this->library(1, $this->fixture->root);
        $this->user = new User();
        $this->other = new User();
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function formats(): iterable
    {
        $formats = ['', '.zip', '.cbz', '.cbr', '.CBZ'];
        foreach ($formats as $from) {
            foreach ($formats as $to) {
                if ($from !== $to) {
                    yield ($from ?: 'folder') . ' to ' . ($to ?: 'folder') => [$from, $to];
                }
            }
        }
    }

    #[DataProvider('formats')]
    public function testInEveryDirection(string $from, string $to): void
    {
        $this->put("A/Season 1/Chapter 1.5$from", 5);
        $this->put('A/Season 1/Chapter 2.zip', 5);
        $this->scan();
        $part = $this->part("Season 1/Chapter 1.5$from");
        $part->setKind(PartKind::Volume)->setNumber(7)->setFixedPosition(2)->setLockedFields(['kind', 'number', 'cover']);
        $this->save($reading = new Progress($part, $this->user)->read(5, false, 0.5));
        $this->save($finished = new Progress($part, $this->other)->read(2, true));
        $this->fixture->remove("A/Season 1/Chapter 1.5$from");
        $this->put("A/Season 1/Chapter 1.5$to", 3);

        $scan = $this->scan();

        $this->assertSame([0, 1, 0, []], [$scan['added'], $scan['updated'], $scan['missing'], $scan['errors']]);
        $this->assertCount(2, $this->parts);
        $this->assertSame(["Season 1/Chapter 1.5$to", $to === '' ? PartType::Folder : PartType::Archive, 3, DiskState::Present], [$part->getPath(), $part->getType(), $part->getPageCount(), $part->getState()]);
        $this->assertSame([PartKind::Volume, 7.0, 2, 2, ['kind', 'number', 'cover']], [$part->getKind(), $part->getNumber(), $part->getFixedPosition(), $part->getPosition(), $part->getLockedFields()]);
        $this->assertSame([3, 0.0, false], [$reading->getPage(), $reading->getPageOffset(), $reading->isFinished()], 'A page after the last one is the last one');
        $this->assertSame([2, true], [$finished->getPage(), $finished->isFinished()]);
        $this->assertContains((string) $part->getId(), array_column($this->removedCovers, 0), 'Its cover is made again');
    }

    public function testBothFormatsWereThereForAWhile(): void
    {
        $this->put('A/Chapter 1.zip', 5);
        $this->scan();
        $old = $this->part('Chapter 1.zip')->setNumber(9)->setLockedFields(['number']);
        $this->put('A/Chapter 1.cbz', 4);
        $this->scan();
        $new = $this->part('Chapter 1.cbz');
        $this->assertCount(2, $this->parts, 'Two parts as long as both are there');
        $third = new User();
        $this->save(new Progress($old, $this->user)->read(5));
        $this->save(new Progress($old, $this->other)->read(2));
        $this->save(new Progress($new, $this->other)->read(3));
        $this->save(new Progress($new, $third)->read(1, true));
        $this->fixture->remove('A/Chapter 1.zip');

        $scan = $this->scan();

        $this->assertSame([0, 0], [$scan['added'], $scan['missing']]);
        $this->assertSame([$old], array_values($this->parts), 'The old row, and all that hangs on it');
        $this->assertSame(['Chapter 1.cbz', 4, 9.0, 1], [$old->getPath(), $old->getPageCount(), $old->getNumber(), $old->getPosition()]);
        $this->assertSame([4, 3, 1], array_map(fn (User $user): int => $this->progressOf($user)->getPage(), [$this->user, $this->other, $third]), 'The place in the new one counts, for who has one');
        $this->assertCount(3, $this->progress);
        $this->assertContains('parts/' . $new->getId(), array_column($this->removedCovers, 0));
    }

    public function testTheCorrectionsOfTheNewOneStayWhenTheOldOneHasNone(): void
    {
        $this->put('A/Chapter 1.zip', 5);
        $this->put('A/Chapter 1.cbz', 5);
        $this->scan();
        $new = $this->part('Chapter 1.cbz')->setNumber(3)->setLockedFields(['number', 'description']);
        $this->save(new Progress($this->part('Chapter 1.zip'), $this->user)->read(4));
        $this->fixture->remove('A/Chapter 1.zip');

        $this->scan();

        $this->assertSame([$new], array_values($this->parts));
        $this->assertSame([3.0, ['number', 'description'], 4], [$new->getNumber(), $new->getLockedFields(), $this->progressOf($this->user)->getPage()]);
        $this->assertSame(PartKind::Chapter, $new->getKind(), 'The name says it');
    }

    public function testNothingIsGuessed(): void
    {
        $this->put('A/Chapter 1', 1);
        $this->put('A/Chapter 2.zip', 1);
        $this->put('B/Chapter 3.zip', 1);
        $this->scan();
        $this->fixture->remove('A/Chapter 1');
        $this->fixture->remove('A/Chapter 2.zip');
        $this->fixture->remove('B/Chapter 3.zip');
        // Two files can be the first one, the second one has another name, and the third one is in another series
        foreach (['A/Chapter 1.zip', 'A/Chapter 1.cbz', 'A/Chapter 02.cbz', 'A/Chapter 3.cbz'] as $path) {
            $this->put($path, 1);
        }

        $scan = $this->scan();

        $this->assertSame([4, 3], [$scan['added'], $scan['missing']]);
        $this->assertSame(DiskState::Missing, $this->part('Chapter 1')->getState());

        $this->fixture->remove('A/Chapter 1.zip');
        $this->scan();
        $this->scan();
        $this->assertCount(1, array_filter($this->parts, static fn (Part $part): bool => $part->getType()->stem($part->getPath()) === 'Chapter 1'), 'Once only one is left, both rows go on with it, one at each scan');
        $this->assertSame([], array_filter($this->parts, static fn (Part $part): bool => in_array($part->getPath(), ['Chapter 1', 'Chapter 1.zip'], true)));
    }

    public function testAZipThatIsNotAPartIsNotTheNewFormat(): void
    {
        $this->put('A/Volume 1', 1);
        $this->put('A/Volume 2', 1);
        $this->scan();
        $this->fixture->remove('A/Volume 1');
        $this->fixture->archive('A/Volume 1.zip', ['Volume 1.epub' => 'x']);

        $this->assertSame(1, $this->scan()['missing']);
        $this->assertSame(DiskState::Missing, $this->part('Volume 1')->getState());
    }

    public function testNamesThatAreNumbers(): void
    {
        $this->put('A/12', 2);
        $this->put('A/13', 2);
        $this->put('A/14.zip', 2);
        $this->scan();
        $ids = array_keys($this->parts);
        $this->put('A/12.zip', 2);
        $this->scan();
        foreach (['12', '14.zip'] as $path) {
            $this->fixture->remove("A/$path");
        }
        $this->put('A/14', 2);

        $this->scan();

        $this->assertSame($ids, array_keys($this->parts));
        $places = array_map(static fn (Part $part): string => $part->getPosition() . ' ' . $part->getPath(), $this->parts);
        sort($places);
        $this->assertSame(['1 12.zip', '2 13', '3 14'], $places);
    }

    private function put(string $path, int $pages): void
    {
        $names = array_map(static fn (int $page): string => "$page.jpg", range(1, $pages));
        preg_match('/\.(zip|cb[zr])$/i', $path) === 1 ? $this->fixture->archive($path, $names) : $this->fixture->folder($path, $names);
    }

    /**
     * @return array<string, mixed>
     */
    private function scan(): array
    {
        clearstatcache();

        return $this->scanner(new ScanProgress(new ArrayAdapter()))->scan($this->library());
    }

    private function part(string $path): Part
    {
        return array_find($this->parts, static fn (Part $part): bool => $part->getPath() === $path) ?? $this->fail("No part $path");
    }

    private function progressOf(User $user): Progress
    {
        return array_find($this->progress, static fn (Progress $progress): bool => $progress->getUser() === $user) ?? $this->fail('No progress');
    }
}
