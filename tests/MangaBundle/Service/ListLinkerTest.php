<?php

namespace App\Tests\MangaBundle\Service;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Repository\ShelfRepository;
use App\MangaBundle\Entity\ListLink;
use App\MangaBundle\Entity\ListManga;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\ListMangaType;
use App\MangaBundle\Repository\ListLinkRepository;
use App\MangaBundle\Repository\ListMangaRepository;
use App\MangaBundle\Repository\SeriesRepository;
use App\MangaBundle\Service\ListLinker;
use App\Tests\MangaBundle\MangaFixture;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The links between the entries of the list and what the user owns, with the tables in memory: which titles are the
 * same, no doubtful match, and the choices of the admins.
 */
class ListLinkerTest extends TestCase
{
    /** @var array<string, ListLink> by tracker and id */
    private array $links = [];

    /** @var list<ListManga> */
    private array $entries = [];

    /** @var list<Series> */
    private array $series = [];

    /** @var list<Shelf> */
    private array $shelves = [];

    /**
     * @return iterable<string, array{string, string, string, string}> main and English title, title and folder of the series
     */
    public static function sameTitles(): iterable
    {
        yield 'the main title' => ['Na Honjaman Level Up', 'Solo Leveling', 'Na Honjaman Level Up', 'x'];
        yield 'the English title, with other signs' => ['Arifureta Nichijou de Sekai Saikyou', 'Arifureta: I Heart Isekai', 'Arifureta - I Heart Isekai', 'x'];
        yield 'the folder of a series an admin renamed' => ['SPY×FAMILY', 'SPY x FAMILY', 'Loid and Anya', 'Spy X Family'];
        yield 'accents and apostrophes' => ['Dragon Head', "I’m a Hérò", 'I\'m a Hero', 'x'];
        yield 'both titles on the same series' => ['Berserk', 'Berserk', 'Berserk', 'Berserk'];
    }

    #[DataProvider('sameTitles')]
    public function testASeriesWithTheSameTitle(string $title, string $titleEn, string $seriesTitle, string $folder): void
    {
        $this->addEntry(1, $title, $titleEn);
        $series = $this->addSeries($folder)->setTitle($seriesTitle);
        $this->addSeries('Another');

        $this->assertSame(['linked' => 1, 'added' => 1], $this->link());
        $this->assertSame($series, $this->links['anilist 1']->getSeries());
        $this->assertFalse($this->links['anilist 1']->isManual());
        $this->assertSame(['linked' => 1, 'added' => 0], $this->link(), 'The same again');
    }

    public function testALightNovelIsLinkedToAShelfAndAMangaToASeries(): void
    {
        $this->addEntry(1, 'Overlord');
        $this->addEntry(2, 'Overlord', type: ListMangaType::light_novel);
        $this->addEntry(3, 'Banished', type: ListMangaType::novel);
        $series = $this->addSeries('Overlord');
        $shelf = $this->addShelf('Overlord', '/Overlord');
        $this->addSeries('Banished');

        $this->link();

        $this->assertSame([$series, null], [$this->links['anilist 1']->getSeries(), $this->links['anilist 1']->getShelf()]);
        $this->assertSame([null, $shelf], [$this->links['anilist 2']->getSeries(), $this->links['anilist 2']->getShelf()]);
        $this->assertArrayNotHasKey('anilist 3', $this->links);
    }

    public function testTheTitleOfAShelfOnRanobeDb(): void
    {
        $shelf = $this->addShelf('Arifureta', '/Arifureta')->setReleases([
            ['title' => "Arifureta: From Commonplace to World's Strongest: Volume 1", 'date' => 20170505],
            ['title' => 'Arifureta: Another One, Vol. 2', 'date' => 20170721],
        ]);
        $folder = $this->addShelf('Gods', '/Gods’ Games We Play');
        $this->addEntry(1, 'Arifureta Shokugyou de Sekai Saikyou', 'Arifureta: From Commonplace to World’s Strongest', type: ListMangaType::light_novel);
        $this->addEntry(2, 'Arifureta Shokugyou de Sekai Saikyou Zero', "Arifureta: From Commonplace to World's Strongest Zero", type: ListMangaType::light_novel);
        $this->addEntry(3, 'Arifureta: Another One', type: ListMangaType::light_novel);
        $this->addEntry(4, 'Kami wa Game ni Ueteiru.', "Gods' Games We Play", type: ListMangaType::light_novel);

        $this->link();

        $this->assertSame(['anilist 1', 'anilist 4'], array_keys($this->links));
        $this->assertSame([$shelf, $folder], array_map(static fn (ListLink $link): ?Shelf => $link->getShelf(), array_values($this->links)));
    }

    public function testADoubtfulMatchIsNoMatch(): void
    {
        // Two entries of a tracker for one series
        $this->addSeries('Citrus');
        $this->addEntry(1, 'Citrus');
        $this->addEntry(2, 'Citrus!');
        // Two shelves, in two libraries, for one entry
        $this->addShelf('Date A Live', '/Date A Live');
        $this->addShelf('Date a live', '/Novels');
        $this->addEntry(3, 'Date A Live', type: ListMangaType::light_novel);
        // The same series in two libraries
        $this->addSeries('Berserk', 1);
        $this->addSeries('Berserk', 2);
        $this->addEntry(7, 'Berserk');
        // The two titles lead to two series
        $this->addSeries('Kimi');
        $this->addSeries('You');
        $this->addEntry(4, 'Kimi', 'You');
        // Only a part of the title
        $this->addSeries('Solo Leveling');
        $this->addEntry(5, 'Solo Leveling: Ragnarok');
        // No letter to compare
        $this->addSeries('…');
        $this->addEntry(6, '!!!');

        $this->assertSame(['linked' => 0, 'added' => 0], $this->link());
    }

    public function testAPlusIsAnotherManga(): void
    {
        $citrus = $this->addSeries('Citrus');
        $this->addEntry(2, 'Citrus+');
        $this->link();
        $this->assertSame([], array_keys($this->links), 'The only entry of the list with a similar title');

        $plus = $this->addSeries('citrus +');
        $this->addEntry(1, 'Citrus');
        $this->link();
        $this->assertSame([$citrus, $plus], [$this->links['anilist 1']->getSeries(), $this->links['anilist 2']->getSeries()]);
    }

    public function testTheTwoTrackersHaveTheSameSeries(): void
    {
        $series = $this->addSeries('Citrus');
        $this->addEntry(1, 'Citrus');
        $this->addEntry(2, 'Citrus', tracker: 'myanimelist');

        $this->link();

        $this->assertSame([$series, $series], [$this->links['anilist 1']->getSeries(), $this->links['myanimelist 2']->getSeries()]);
    }

    public function testTheChoiceOfAnAdminStays(): void
    {
        $citrus = $this->addSeries('Citrus');
        $other = $this->addSeries('Other');
        $first = $this->addEntry(1, 'Citrus');
        $second = $this->addEntry(2, 'Citrus!');
        $linker = $this->linker();

        $linker->choose($second, $citrus);
        $linker->link();
        $this->assertSame(['anilist 2'], array_keys($this->links), 'The other entry with this title is not the series');

        $linker->choose($second, null);
        $linker->link();
        $this->assertNull($this->links['anilist 2']->getSeries(), 'Not found again');
        $this->assertSame($citrus, $this->links['anilist 1']->getSeries(), 'Now only one entry is left');

        $linker->choose($first, $other);
        $this->assertSame(['linked' => 1, 'added' => 0], $linker->link());
        $this->assertSame($other, $this->links['anilist 1']->getSeries());
        $this->assertTrue($this->links['anilist 1']->isManual());

        // The rows of the list are written again at each refresh, and an entry may be gone for a while
        $this->entries = [];
        $linker->link();
        $this->assertCount(2, $this->links);
    }

    public function testASeriesStoredBeforeTheLibrariesKeepsItsLink(): void
    {
        $this->addEntry(1, 'Citrus');
        $citrus = $this->addSeries('Citrus');
        $this->link();
        new \ReflectionProperty($citrus, 'library')->setValue($citrus, null);

        $this->assertSame(['linked' => 1, 'added' => 0], $this->link(), 'It is still there when a library takes the series');
        $this->assertSame($citrus, $this->links['anilist 1']->getSeries());
    }

    public function testASeriesOfALibraryGoesBeforeOneThatIsInNone(): void
    {
        $this->addEntry(1, 'Citrus');
        $old = $this->addSeries('Citrus');
        $this->link();
        new \ReflectionProperty($old, 'library')->setValue($old, null);
        $new = $this->addSeries('citrus');

        $this->link();

        $this->assertSame($new, $this->links['anilist 1']->getSeries());
    }

    public function testALinkThatDoesNotMatchAnyMoreGoesAway(): void
    {
        $this->addEntry(1, 'Citrus');
        $this->addEntry(2, 'Berserk');
        $citrus = $this->addSeries('Citrus');
        $berserk = $this->addSeries('Berserk');
        $this->link();

        array_pop($this->series);
        $renamed = $this->addSeries('A folder')->setTitle('Citrus');
        $this->assertSame(['linked' => 0, 'added' => 0], $this->link(), 'Two series have the title now, and the other one is missing on the disk');

        $this->series = [$renamed, $berserk];
        $this->assertSame(['linked' => 2, 'added' => 2], $this->link());
        $this->assertNotSame($citrus, $this->links['anilist 1']->getSeries());
    }

    public function testTheReleasesOfASeriesGoAwayWithItsLink(): void
    {
        $entry = $this->addEntry(1, 'Citrus');
        $citrus = $this->addSeries('Citrus');
        $other = $this->addSeries('Other');
        $this->link();
        $read = new \DateTimeImmutable();
        $citrus->setReleases(7, [['number' => 1.0, 'date' => '2020-01-01']], $read);

        $this->link();
        $this->assertSame($read, $citrus->getReleasesChecked(), 'The link is the same');

        $this->linker()->choose($entry, $other);
        $this->assertSame([null, null, null], [$citrus->getMangabakaId(), $citrus->getReleases(), $citrus->getReleasesChecked()], 'They may be the ones of another manga');

        $this->links = [];
        $this->link();
        $citrus->setReleases(7, [], $read)->setTitle('Renamed');
        $this->series = [$other];
        $this->link();
        $this->assertNull($citrus->getReleasesChecked());
    }

    public function testTheReleasesStayWithTheLinkOfTheOtherTracker(): void
    {
        $this->addEntry(1, 'Citrus', tracker: 'myanimelist');
        $citrus = $this->addSeries('Citrus');
        $this->link();
        $read = new \DateTimeImmutable();
        $citrus->setReleases(7, [['number' => 1.0, 'date' => '2020-01-01']], $read);

        $second = $this->addEntry(2, 'Citrus');
        $this->link();
        $this->assertCount(2, $this->links);
        $this->assertSame($read, $citrus->getReleasesChecked(), 'The first refresh of the other tracker');

        array_pop($this->entries);
        $this->link();
        $this->assertCount(1, $this->links);
        $this->assertSame($read, $citrus->getReleasesChecked(), 'Its entry left the list');

        $this->linker()->choose($second, $citrus);
        $this->assertSame($read, $citrus->getReleasesChecked(), 'Linked by hand');

        $this->linker()->choose($second, null);
        $this->assertNull($citrus->getReleasesChecked(), 'An admin says that it was wrong: they may come from it');

        $citrus->setReleases(7, [['number' => 1.0, 'date' => '2020-01-01']], $read);
        $this->entries = [];
        $this->link();
        $this->assertNull($citrus->getReleasesChecked(), 'The last link');
    }

    public function testTheReleasesGoAwayWhenAnAdminLinksAnotherEntryOfTheSameTracker(): void
    {
        $this->addEntry(1, 'Citrus');
        $other = $this->addEntry(2, 'Citrus Comic Anthology');
        $citrus = $this->addSeries('Citrus');
        $this->link();
        $citrus->setReleases(7, [], $read = new \DateTimeImmutable());

        $this->linker()->choose($other, $citrus);
        $this->assertNull($citrus->getReleasesChecked());

        // Read again before the search removes the link of the first entry
        $citrus->setReleases(7, [], $read);
        $this->link();
        $this->assertSame(['anilist 2'], array_keys($this->links));
        $this->assertNull($citrus->getReleasesChecked());

        $citrus->setReleases(8, [], $read);
        $this->link();
        $this->assertSame($read, $citrus->getReleasesChecked());
    }

    private function addEntry(int $id, string $title, string $titleEn = '', ListMangaType $type = ListMangaType::manga, string $tracker = 'anilist'): ListManga
    {
        return $this->entries[] = new ListManga()->setId($id)->setTracker($tracker)->setTitle($title)->setTitleEn($titleEn)->setMediaType($type);
    }

    private function addSeries(string $folder, int $library = 1): Series
    {
        return $this->series[] = self::withId(new Series(MangaFixture::library($library), $folder));
    }

    private function addShelf(string $name, string $path): Shelf
    {
        return $this->shelves[] = self::withId(new Shelf()->setName($name)->setPath($path));
    }

    /**
     * @template T of Series|Shelf
     *
     * @param T $entity
     *
     * @return T
     */
    private static function withId(Series|Shelf $entity): Series|Shelf
    {
        static $id = 0;
        new \ReflectionProperty($entity, 'id')->setValue($entity, ++$id);

        return $entity;
    }

    /**
     * @return array{linked: int, added: int}
     */
    private function link(): array
    {
        return $this->linker()->link();
    }

    private function linker(): ListLinker
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(function (ListLink $link): void {
            $this->links[$link->getTracker() . ' ' . $link->getId()] = $link;
        });
        $entityManager->method('remove')->willReturnCallback(function (ListLink $link): void {
            unset($this->links[$link->getTracker() . ' ' . $link->getId()]);
        });
        $linkRepository = $this->createStub(ListLinkRepository::class);
        $linkRepository->method('findAll')->willReturnCallback(fn (): array => array_values($this->links));
        $linkRepository->method('count')->willReturnCallback(fn (array $criteria): int => count(array_filter(
            $this->links,
            static fn (ListLink $link): bool => $link->getSeries() === $criteria['series'] && $link->getTracker() === $criteria['tracker'],
        )));
        $linkRepository->method('findByEntry')->willReturnCallback(fn (ListManga $entry): ?ListLink => $this->links[$entry->getTracker() . ' ' . $entry->getId()] ?? null);
        $listRepository = $this->createStub(ListMangaRepository::class);
        $listRepository->method('findAll')->willReturnCallback(fn (): array => $this->entries);
        $seriesRepository = $this->createStub(SeriesRepository::class);
        $seriesRepository->method('findBy')->willReturnCallback(function (array $criteria): array {
            self::assertSame(['missing' => false], $criteria);

            return $this->series;
        });
        $shelfRepository = $this->createStub(ShelfRepository::class);
        $shelfRepository->method('findAll')->willReturnCallback(fn (): array => $this->shelves);

        return new ListLinker($listRepository, $linkRepository, $seriesRepository, $shelfRepository, $entityManager);
    }
}
