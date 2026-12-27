<?php

namespace App\Tests\MangaBundle\Service;

use App\AnimeBundle\Service\AnimeSettings;
use App\MangaBundle\Entity\ListLink;
use App\MangaBundle\Entity\ListManga;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Repository\ListLinkRepository;
use App\MangaBundle\Repository\ListMangaRepository;
use App\MangaBundle\Service\ListEntryView;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * What the user owns of an entry, with the shelf only for who has the role of the books, and which entry is the one of a
 * series.
 */
class ListEntryViewTest extends TestCase
{
    private const array TARGETS = [
        ['id' => 1, 'seriesId' => 6, 'seriesTitle' => 'Solo Leveling', 'seriesLibraryId' => 2, 'shelfId' => null, 'shelfName' => null, 'shelfLibraryId' => null, 'volumes' => 3, 'chapters' => 40, 'books' => 0],
        ['id' => 2, 'seriesId' => null, 'seriesTitle' => null, 'seriesLibraryId' => null, 'shelfId' => 36, 'shelfName' => 'Arifureta', 'shelfLibraryId' => 5, 'volumes' => 0, 'chapters' => 0, 'books' => 12],
    ];

    public function testWhatIsOwned(): void
    {
        $this->assertSame([
            1 => ['kind' => 'series', 'id' => 6, 'library_id' => 2, 'title' => 'Solo Leveling', 'volumes' => 3, 'chapters' => 40, 'url' => null],
            2 => ['kind' => 'shelf', 'id' => 36, 'library_id' => null, 'title' => 'Arifureta', 'volumes' => 12, 'chapters' => 0, 'url' => 'https://books.test/libraries/5/shelves/36'],
        ], $this->view()->owned('anilist'));
    }

    public function testAUserWithoutTheBooksOnlySeesHowMany(): void
    {
        $this->assertSame(
            ['kind' => 'shelf', 'id' => null, 'library_id' => null, 'title' => null, 'volumes' => 12, 'chapters' => 0, 'url' => null],
            $this->view(books: false)->owned('anilist')[2],
        );
    }

    /**
     * @return iterable<string, array{list<array{string, int}>, list<array{string, int}>, ?array{string, int}}> links and
     *                                                                                                          entries
     */
    public static function links(): iterable
    {
        yield 'the main tracker' => [[['anilist', 1], ['myanimelist', 2]], [['anilist', 1], ['myanimelist', 2]], ['myanimelist', 2]];
        yield 'only the other one' => [[['anilist', 1]], [['anilist', 1]], ['anilist', 1]];
        yield 'an entry that left the list of the main tracker' => [[['anilist', 1], ['myanimelist', 2]], [['anilist', 1]], ['anilist', 1]];
        yield 'two of them' => [[['myanimelist', 2], ['myanimelist', 3]], [['myanimelist', 2], ['myanimelist', 3]], ['myanimelist', 2]];
        yield 'none' => [[], [['anilist', 1]], null];
    }

    /**
     * @param list<array{string, int}> $links
     * @param list<array{string, int}> $entries
     * @param array{string, int}|null  $expected
     */
    #[DataProvider('links')]
    public function testTheEntryOfASeries(array $links, array $entries, ?array $expected): void
    {
        $entry = $this->view($links, $entries)->ofSeries(new Series(MangaFixture::library(), 'A'));

        $this->assertSame($expected, $entry === null ? null : [$entry->getTracker(), $entry->getId()]);
    }

    /**
     * @param list<array{string, int}> $links
     * @param list<array{string, int}> $entries
     */
    private function view(array $links = [], array $entries = [], bool $books = true): ListEntryView
    {
        $entry = static fn (array $key): ListManga => new ListManga()->setTracker($key[0])->setId($key[1]);
        $linkRepository = $this->createStub(ListLinkRepository::class);
        $linkRepository->method('findTargets')->willReturn(self::TARGETS);
        $linkRepository->method('findBy')->willReturn(array_map(static fn (array $key): ListLink => new ListLink($entry($key)), $links));
        $listRepository = $this->createStub(ListMangaRepository::class);
        $listRepository->method('findOneBy')->willReturnCallback(static fn (array $criteria): ?ListManga => in_array([$criteria['tracker'], $criteria['id']], $entries, true) ? $entry([$criteria['tracker'], $criteria['id']]) : null);
        $settings = $this->createConfiguredStub(AnimeSettings::class, ['mainTracker' => 'myanimelist']);
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(static fn (string $route, array $parameters): string => $route === 'books_index' ? 'https://books.test/' . $parameters['path'] : '');
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturnCallback(static fn (string $role): bool => $role !== 'ROLE_USER_BOOKS' || $books);

        return new ListEntryView($linkRepository, $listRepository, $settings, $urlGenerator, $authorizationChecker);
    }
}
