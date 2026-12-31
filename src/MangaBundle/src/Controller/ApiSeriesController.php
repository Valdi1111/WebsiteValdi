<?php

namespace App\MangaBundle\Controller;

use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Metadata\MetadataFilter;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\Api\SeriesBulkInput;
use App\MangaBundle\Model\Api\SeriesIdsInput;
use App\MangaBundle\Model\Api\SeriesInput;
use App\MangaBundle\Model\Api\SeriesListQuery;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\SeriesMetadataRepository;
use App\MangaBundle\Repository\SeriesRepository;
use App\MangaBundle\Service\PlainNumberUpdater;
use App\MangaBundle\Service\ReadingMarks;
use App\MangaBundle\Service\SeriesView;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The series of a library and their parts, with the progress of the user. The shape of the answers is in the README of
 * the bundle.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_USER_MANGA', null, 'Access Denied.')]
#[Route('/api/libraries/{library}', name: 'api_libraries_id_', requirements: ['library' => '\d+'], format: 'json')]
class ApiSeriesController extends AbstractController
{
    use LibraryRouteTrait;

    public function __construct(
        private readonly SeriesView             $view,
        private readonly SeriesRepository       $seriesRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * One page of the list, searched, filtered and sorted on the server: {series, series_count, total_count,
     * missing_count, translation_groups, metadata_values}.
     */
    #[Route('/series', name: 'series', methods: ['GET'])]
    public function list(
        #[CurrentUser] User $user,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST, mapWhenEmpty: true)] SeriesListQuery $query,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST, mapWhenEmpty: true)] MetadataFilter $metadata,
    ): Response {
        $result = $this->seriesRepository->search($this->library, $user, $query, $metadata);

        return $this->json(['series' => $this->view->list($user, $result['series'])] + $result);
    }

    /**
     * Gives several series the same reading mode, the same direction, or both.
     */
    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/series', name: 'series_edit', methods: ['PUT'])]
    public function editSeveral(#[MapRequestPayload] SeriesBulkInput $input): Response
    {
        $series = $this->seriesRepository->findInLibrary($this->library, $input->series);
        foreach ($series as $item) {
            $item->setReadingMode($input->readingMode ?? $item->getReadingMode())->setReadingDirection($input->readingDirection ?? $item->getReadingDirection());
        }
        $this->entityManager->flush();

        return $this->json(['series' => self::ids($series)]);
    }

    /**
     * Marks every part of some series as read by the user, or as if they had never opened them.
     */
    #[Route('/series/mark-{type}', name: 'series_mark', requirements: ['type' => 'read|unread'], methods: ['PUT'])]
    public function mark(#[CurrentUser] User $user, #[MapRequestPayload] SeriesIdsInput $input, string $type, PartRepository $partRepository, ReadingMarks $marks): Response
    {
        $series = $this->seriesRepository->findInLibrary($this->library, $input->series);
        foreach ($series as $item) {
            $marks->mark($user, $partRepository->findBySeries($item), $type === 'read');
        }
        $this->entityManager->flush();

        return $this->json(['series' => self::ids($series)]);
    }

    #[Route('/series/{series}', name: 'series_id', requirements: ['series' => '\d+'], methods: ['GET'])]
    public function get(
        #[CurrentUser] User                               $user,
        #[MapEntity(message: 'Series not found.')] Series $series,
    ): Response {
        return $this->json($this->view->detail($user, $series));
    }

    /**
     * A title that changes is locked: no refresh of the metadata changes it.
     */
    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/series/{series}', name: 'series_id_edit', requirements: ['series' => '\d+'], methods: ['PUT'])]
    public function edit(
        #[CurrentUser] User                               $user,
        #[MapEntity(message: 'Series not found.')] Series $series,
        #[MapRequestPayload] SeriesInput                  $input,
        PlainNumberUpdater                                $updater,
        SeriesMetadataRepository                          $metadataRepository,
    ): Response {
        $title = trim($input->title);
        if ($title !== $series->getTitle()) {
            $series->setTitle($title);
            $metadataRepository->findOrNew($series)->lock('title');
        }
        $series->setReadingMode($input->readingMode)
            ->setReadingDirection($input->readingDirection)
            ->setOriginalUrl(self::text($input->originalUrl))
            ->setTranslationGroup(self::text($input->translationGroup));
        if ($input->plainNumber !== $series->getPlainNumber()) {
            $updater->updateSeries($series->setPlainNumber($input->plainNumber));
        }
        $this->entityManager->flush();

        return $this->json($this->view->detail($user, $series));
    }

    private static function text(?string $text): ?string
    {
        $text = trim($text ?? '');

        return $text === '' ? null : $text;
    }

    /**
     * @param list<Series> $series
     *
     * @return list<int>
     */
    private static function ids(array $series): array
    {
        return array_map(static fn (Series $item): int => (int) $item->getId(), $series);
    }
}
