<?php

namespace App\MangaBundle\Service;

use App\AnimeBundle\Service\AnimeSettings;
use App\MangaBundle\Entity\ListLink;
use App\MangaBundle\Entity\ListManga;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Repository\ListLinkRepository;
use App\MangaBundle\Repository\ListMangaRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * What the user owns of the entries of the list, and the entry of a series, as the API answers them.
 *
 * @phpstan-type Owned array{kind: 'series'|'shelf', id: ?int, library_id: ?int, title: ?string, volumes: int, chapters: int, url: ?string}
 */
class ListEntryView
{
    public function __construct(
        private readonly ListLinkRepository            $linkRepository,
        private readonly ListMangaRepository           $listRepository,
        private readonly AnimeSettings                 $settings,
        private readonly UrlGeneratorInterface         $urlGenerator,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * @param ?int $id only this entry
     *
     * @return array<int, Owned> by the id of the entry
     */
    public function owned(string $tracker, ?int $id = null): array
    {
        $seesShelves = $this->authorizationChecker->isGranted('ROLE_USER_BOOKS');
        $owned = [];
        foreach ($this->linkRepository->findTargets($tracker, $id) as $row) {
            $owned[$row['id']] = $row['seriesId'] !== null ? [
                'kind' => 'series',
                'id' => $row['seriesId'],
                'library_id' => $row['seriesLibraryId'],
                'title' => $row['seriesTitle'],
                'volumes' => $row['volumes'],
                'chapters' => $row['chapters'],
                'url' => null,
            ] : [
                'kind' => 'shelf',
                'id' => $seesShelves ? $row['shelfId'] : null,
                'library_id' => null,
                'title' => $seesShelves ? $row['shelfName'] : null,
                'volumes' => $row['books'],
                'chapters' => 0,
                'url' => $seesShelves && $row['shelfLibraryId'] !== null
                    ? $this->urlGenerator->generate('books_index', ['path' => "libraries/{$row['shelfLibraryId']}/shelves/{$row['shelfId']}"], UrlGeneratorInterface::ABSOLUTE_URL)
                    : null,
            ];
        }

        return $owned;
    }

    /**
     * The entry of a series in the list of the main tracker, or in the other one when only that one is linked. The first
     * one when an admin linked more than one.
     */
    public function ofSeries(Series $series): ?ListManga
    {
        $links = $this->linkRepository->findBy(['series' => $series], ['id' => \SortDirection::Ascending]);
        $main = $this->settings->mainTracker();
        usort($links, static fn (ListLink $a, ListLink $b): int => ($b->getTracker() === $main) <=> ($a->getTracker() === $main));
        foreach ($links as $link) {
            // The link stays when the entry leaves the list
            $entry = $this->listRepository->findOneBy(['id' => $link->getId(), 'tracker' => $link->getTracker()]);
            if ($entry !== null) {
                return $entry;
            }
        }

        return null;
    }
}
