<?php

namespace App\MangaBundle\Controller;

use App\AnimeBundle\Service\Tracker\AniListTracker;
use App\AnimeBundle\Service\Tracker\MyAnimeListTracker;
use App\BooksBundle\Repository\ShelfRepository;
use App\CoreBundle\Model\StandardTable\TableConfiguration;
use App\CoreBundle\Model\StandardTable\TableParameters;
use App\MangaBundle\Entity\ListManga;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\Api\ListLinkInput;
use App\MangaBundle\Repository\ListLinkRepository;
use App\MangaBundle\Repository\ListMangaRepository;
use App\MangaBundle\Repository\SeriesRepository;
use App\MangaBundle\Service\ListEntryView;
use App\MangaBundle\Service\ListLinker;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The manga list of the user on each tracker, as the last refresh read it, with what the user owns of each entry.
 */
#[IsGranted('ROLE_USER_MANGA', null, 'Access Denied.')]
#[Route('/api/list', name: 'api_list_', requirements: ['tracker' => MyAnimeListTracker::TRACKER_NAME . '|' . AniListTracker::TRACKER_NAME, 'id' => '\d+'], format: 'json')]
class ApiListController extends AbstractController
{
    public function __construct(
        private readonly ListEntryView       $view,
        private readonly ListLinkRepository  $linkRepository,
        private readonly SeriesRepository    $seriesRepository,
        private readonly ShelfRepository     $shelfRepository,
    ) {
    }

    #[Route('/{tracker}/table', name: 'table', methods: ['GET'])]
    public function table(
        string              $tracker,
        ListMangaRepository $listRepository,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        TableParameters     $params,
    ): Response {
        // Not a column of the list: the filter becomes a list of ids
        $owned = $this->view->owned($tracker);
        $filter = self::takeOwnedFilter($params);

        $config = static fn (?string $filter = null): TableConfiguration => new TableConfiguration(
            rootEntityClass: ListManga::class,
            fieldMappings: [
                'id' => 'e.id',
                'tracker' => 'e.tracker',
                'title' => 'e.title',
                'title_en' => 'e.titleEn',
                'num_volumes' => 'e.numVolumes',
                'num_chapters' => 'e.numChapters',
                'num_volumes_read' => 'e.numVolumesRead',
                'num_chapters_read' => 'e.numChaptersRead',
                'score' => 'e.score',
                'status' => 'e.status',
                'media_type' => 'e.mediaType',
                'nsfw' => 'e.nsfw',
            ],
            rowTransformer: static fn (array $row): array => $row + ['owned' => $owned[$row['id']] ?? null],
            queryModifier: static function (QueryBuilder $qb, string $alias) use ($tracker, $filter, $owned): void {
                $qb->andWhere("$alias.tracker = :fixedTracker")->setParameter('fixedTracker', $tracker);
                if ($filter !== null) {
                    // No id is 0
                    $qb->andWhere(sprintf('%s.id %s (:owned)', $alias, $filter === 'owned' ? 'IN' : 'NOT IN'))
                        ->setParameter('owned', array_keys($owned) ?: [0]);
                }
            },
        );

        return $this->json([
            'rows' => $listRepository->getTableRows($params, $config($filter)),
            'count' => $listRepository->getTableCount($params, $config($filter)),
            'total_count' => $listRepository->getTableUnfilteredCount($config()),
        ]);
    }

    #[Route('/{tracker}/{id}', name: 'id', methods: ['GET'])]
    public function get(
        #[MapEntity(mapping: ['id' => 'id', 'tracker' => 'tracker'], message: 'Entry not found.')]
        ListManga $entry,
    ): Response {
        return $this->json([
            'entry' => $entry,
            'owned' => $this->view->owned($entry->getTracker(), $entry->getId())[$entry->getId()] ?? null,
            'manual' => $this->linkRepository->findByEntry($entry)?->isManual() ?? false,
        ]);
    }

    /**
     * What an admin can link an entry to: {targets: [{id, title, place}]}, the shelves of every library for a light novel,
     * which need the role of the books, the series of every library of the manga for the others. `place` is the library,
     * and the folder of a series whose title is another one.
     */
    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/{tracker}/{id}/targets', name: 'id_targets', methods: ['GET'])]
    public function targets(
        #[MapEntity(mapping: ['id' => 'id', 'tracker' => 'tracker'], message: 'Entry not found.')]
        ListManga $entry,
    ): Response {
        $targets = [];
        if ($entry->getMediaType()->isNovel()) {
            $this->denyAccessUnlessGranted('ROLE_USER_BOOKS', null, 'Access Denied.');
            foreach ($this->shelfRepository->findBy([], ['name' => \SortDirection::Ascending]) as $shelf) {
                $targets[] = ['id' => $shelf->getId(), 'title' => $shelf->getName(), 'place' => $shelf->getLibrary()?->getName()];
            }
        } else {
            foreach ($this->seriesRepository->findInLibraries() as $series) {
                $place = $series->getLibrary()->getName() . ($series->getPath() === $series->getTitle() ? '' : ': ' . $series->getPath());
                $targets[] = ['id' => $series->getId(), 'title' => $series->getTitle(), 'place' => $place];
            }
        }

        return $this->json(['targets' => $targets]);
    }

    /**
     * The choice of an admin, which the search by title never changes. Answers as get().
     */
    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/{tracker}/{id}/link', name: 'id_link', methods: ['PUT'])]
    public function link(
        #[MapEntity(mapping: ['id' => 'id', 'tracker' => 'tracker'], message: 'Entry not found.')]
        ListManga                           $entry,
        #[MapRequestPayload] ListLinkInput $input,
        ListLinker                          $linker,
    ): Response {
        $target = null;
        if ($entry->getMediaType()->isNovel()) {
            $this->denyAccessUnlessGranted('ROLE_USER_BOOKS', null, 'Access Denied.');
            $target = $input->target === null ? null : $this->shelfRepository->find($input->target) ?? throw MangaException::notFound('Shelf not found.');
        } elseif ($input->target !== null) {
            $target = $this->seriesRepository->find($input->target) ?? throw MangaException::notFound('Series not found.');
        }
        $linker->choose($entry, $target);

        return $this->get($entry);
    }

    /**
     * "Find owned": searches the entries of the two trackers by title again. {linked, added}.
     */
    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/link', name: 'link', methods: ['POST'])]
    public function linkAll(ListLinker $linker): Response
    {
        return $this->json($linker->link());
    }

    /**
     * "Sync": queues the refresh of the list, on the core_async worker.
     */
    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/{tracker}/refresh', name: 'refresh', methods: ['POST'])]
    public function refresh(string $tracker, MessageBusInterface $bus): Response
    {
        $bus->dispatch(new RunCommandMessage("manga:list:refresh --tracker $tracker"), [new TransportNamesStamp('core_async')]);

        return $this->json(['ok' => true]);
    }

    /**
     * Removes the filter on "owned" from the filters of the columns.
     *
     * @return 'owned'|'not_owned'|null null without the filter, and with both its values
     */
    private static function takeOwnedFilter(TableParameters $params): ?string
    {
        $filters = $params->getFilters();
        $rules = $filters['owned'] ?? [];
        unset($filters['owned']);
        $params->setFilters($filters);

        $values = array_merge([], ...array_map(static fn (array $rule): array => (array) ($rule['value'] ?? []), isset($rules['operator']) ? [$rules] : array_values($rules)));
        $chosen = array_values(array_intersect(['owned', 'not_owned'], $values));

        return count($chosen) === 1 ? $chosen[0] : null;
    }
}
