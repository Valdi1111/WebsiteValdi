<?php

namespace App\MangaBundle\Service;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Repository\ShelfRepository;
use App\BooksBundle\Service\Release\NewVolumeFinder;
use App\BooksBundle\Service\Release\RanobeDbClient;
use App\MangaBundle\Entity\ListLink;
use App\MangaBundle\Entity\ListManga;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Repository\ListLinkRepository;
use App\MangaBundle\Repository\ListMangaRepository;
use App\MangaBundle\Repository\SeriesRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Links the entries of the list to what the user owns by their title: a light novel or a novel to a shelf of any library
 * of the books, the others to a series of any library of the manga.
 *
 * Only a certain match counts: the whole title is the same, the entry matches one thing, and nothing else of the same
 * tracker matches that thing. What an admin chose is left alone.
 */
class ListLinker
{
    public function __construct(
        private readonly ListMangaRepository    $listRepository,
        private readonly ListLinkRepository     $linkRepository,
        private readonly SeriesRepository       $seriesRepository,
        private readonly ShelfRepository        $shelfRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Searches again for every entry of the two trackers. A link found before goes away when its titles do not match any
     * more.
     *
     * @return array{linked: int, added: int} the links after it, and how many of them are new
     */
    public function link(): array
    {
        $links = $before = $taken = [];
        foreach ($this->linkRepository->findAll() as $link) {
            $links[self::key($link)] = $link;
            if ($link->getSeries() !== null) {
                $before[] = [$link, $link->getSeries()];
            }
            $target = $link->getSeries() ?? $link->getShelf();
            if ($link->isManual() && $target !== null) {
                $taken[self::targetKey($link, $target)] = true;
            }
        }

        $seriesTitles = static fn (Series $series): array => [$series->getTitle(), $series->getPath()];
        $allSeries = $this->seriesRepository->findBy(['missing' => false]);
        // The ones stored before the libraries keep their links until they join one, but give way to the others
        $series = self::byTitle(array_filter($allSeries, static fn (Series $series): bool => $series->getLibrary() !== null), $seriesTitles)
            + self::byTitle($allSeries, $seriesTitles);
        $shelves = self::byTitle($this->shelfRepository->findAll(), self::shelfTitles(...));
        /** @var array<string, list<array{ListManga, Series|Shelf}>> $matches by what is matched */
        $matches = [];
        foreach ($this->listRepository->findAll() as $entry) {
            if (($links[self::key($entry)] ?? null)?->isManual()) {
                continue;
            }
            $titles = $entry->getMediaType()->isNovel() ? $shelves : $series;
            $found = ($titles[self::normalize($entry->getTitle())] ?? []) + ($titles[self::normalize($entry->getTitleEn())] ?? []);
            if (count($found) === 1) {
                $target = current($found);
                $matches[self::targetKey($entry, $target)][] = [$entry, $target];
            }
        }

        $added = 0;
        $kept = [];
        foreach (array_diff_key($matches, $taken) as $match) {
            if (count($match) > 1) {
                continue;
            }
            [$entry, $target] = $match[0];
            $key = self::key($entry);
            if (!isset($links[$key])) {
                $this->entityManager->persist($links[$key] = new ListLink($entry));
                ++$added;
            }
            $links[$key]->setTarget($target);
            $kept[$key] = true;
        }
        foreach (array_diff_key($links, $kept) as $key => $link) {
            if (!$link->isManual()) {
                $this->entityManager->remove($link->setTarget(null));
                unset($links[$key]);
            }
        }
        self::forgetReleases($before);
        $this->entityManager->flush();

        return [
            'linked' => count(array_filter($links, static fn (ListLink $link): bool => ($link->getSeries() ?? $link->getShelf()) !== null)),
            'added' => $added,
        ];
    }

    /**
     * The choice of an admin.
     *
     * @param Series|Shelf|null $target null: nothing the user owns is this entry
     */
    public function choose(ListManga $entry, Series|Shelf|null $target): void
    {
        $link = $this->linkRepository->findByEntry($entry);
        if ($link === null) {
            $this->entityManager->persist($link = new ListLink($entry));
        }
        $old = $link->getSeries();
        if ($old !== $target) {
            // The volumes read for the two series may come from the entry that was wrong
            $old?->forgetReleases();
            if ($target instanceof Series && $this->linkRepository->count(['series' => $target, 'tracker' => $entry->getTracker()]) > 0) {
                $target->forgetReleases();
            }
        }
        $link->setTarget($target)->setManual(true);
        $this->entityManager->flush();
    }

    /**
     * For the series that lost a link: their volumes may be the ones of another manga. With the same link as before on
     * the other tracker it is still the same one.
     *
     * @param list<array{ListLink, Series}> $before the links before the search, with the series they had
     */
    private static function forgetReleases(array $before): void
    {
        foreach ($before as [$link, $series]) {
            $stays = static fn (array $other): bool => $other[1] === $series && $other[0]->getSeries() === $series && $other[0]->getTracker() !== $link->getTracker();
            if ($link->getSeries() !== $series && !array_any($before, $stays)) {
                $series->forgetReleases();
            }
        }
    }

    /**
     * The name, the folder, and the title of its series on RanobeDB, which is the whole English one ("Arifureta" is
     * "Arifureta: From Commonplace to World's Strongest").
     *
     * @return list<string>
     */
    private static function shelfTitles(Shelf $shelf): array
    {
        return [
            (string) $shelf->getName(),
            basename((string) $shelf->getPath()),
            NewVolumeFinder::titleBeforeNumber($shelf->getReleases()[0]['title'] ?? '') ?? '',
        ];
    }

    /**
     * @template T of Series|Shelf
     *
     * @param array<T>                   $items
     * @param callable(T): list<string> $titles
     *
     * @return array<string, array<int, T>> normalised title => id => item
     */
    private static function byTitle(array $items, callable $titles): array
    {
        $byTitle = [];
        foreach ($items as $item) {
            foreach ($titles($item) as $title) {
                $byTitle[self::normalize($title)][(int) $item->getId()] = $item;
            }
        }
        unset($byTitle['']);

        return $byTitle;
    }

    /**
     * A "+" counts, unlike the other signs: "Citrus+" is not "Citrus".
     */
    private static function normalize(string $title): string
    {
        return RanobeDbClient::normalize(str_replace('+', ' plus ', $title));
    }

    private static function key(ListManga|ListLink $entry): string
    {
        return $entry->getTracker() . ' ' . $entry->getId();
    }

    private static function targetKey(ListManga|ListLink $entry, Series|Shelf $target): string
    {
        return $entry->getTracker() . ' ' . $target::class . ' ' . $target->getId();
    }
}
