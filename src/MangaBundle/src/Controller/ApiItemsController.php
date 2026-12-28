<?php

namespace App\MangaBundle\Controller;

use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\Api\ItemsInput;
use App\MangaBundle\Model\Api\PathsInput;
use App\MangaBundle\Model\ItemSelection;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\SeriesRepository;
use App\MangaBundle\Service\Ignore\IgnoredItems;
use App\MangaBundle\Service\Items\ItemIgnorer;
use App\MangaBundle\Service\Items\ItemRemover;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Delete", "Ignore" and "Restore" of the admins, for the series and the parts of a library. The ids of another library
 * are left out.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
#[Route('/api/libraries/{library}', name: 'api_libraries_id_', requirements: ['library' => '\d+'], format: 'json')]
class ApiItemsController extends AbstractController
{
    use LibraryRouteTrait;

    public function __construct(
        private readonly SeriesRepository $seriesRepository,
        private readonly PartRepository   $partRepository,
    ) {
    }

    /**
     * What a deletion would take: {series, parts, missing, size, users} (ItemRemover::describe()).
     */
    #[Route('/removal', name: 'removal', methods: ['POST'])]
    public function describe(#[MapRequestPayload] ItemsInput $input, ItemRemover $remover): Response
    {
        return $this->json($remover->describe($this->select($input)));
    }

    /**
     * {series, parts}: how many were removed. 409 while a scan of the library waits or runs.
     */
    #[Route('/remove', name: 'remove', methods: ['POST'])]
    public function remove(#[MapRequestPayload] ItemsInput $input, ItemRemover $remover): Response
    {
        return $this->json($remover->remove($this->select($input), $input->files));
    }

    /**
     * {series, parts}: how many are ignored now.
     */
    #[Route('/ignore', name: 'ignore', methods: ['POST'])]
    public function ignore(#[MapRequestPayload] ItemsInput $input, ItemIgnorer $ignorer): Response
    {
        return $this->json($ignorer->ignore($this->select($input)));
    }

    /**
     * {items}: the folders of series that are ignored (IgnoredItems).
     */
    #[Route('/ignored', name: 'ignored', methods: ['GET'])]
    public function ignored(IgnoredItems $items): Response
    {
        return $this->json(['items' => $items->ofLibrary($this->library)]);
    }

    /**
     * {items}: what is ignored inside a series.
     */
    #[Route('/series/{series}/ignored', name: 'series_id_ignored', requirements: ['series' => '\d+'], methods: ['GET'])]
    public function ignoredInSeries(#[MapEntity(message: 'Series not found.')] Series $series, IgnoredItems $items): Response
    {
        return $this->json(['items' => $items->ofSeries($series)]);
    }

    /**
     * {restored}: how many are no longer ignored. 422 for a rule that cannot be undone from here.
     */
    #[Route('/restore', name: 'restore', methods: ['POST'])]
    public function restore(#[MapRequestPayload] PathsInput $input, ItemIgnorer $ignorer): Response
    {
        return $this->json(['restored' => $ignorer->restore($this->library, $input->paths)]);
    }

    private function select(ItemsInput $input): ItemSelection
    {
        return new ItemSelection(
            $this->library,
            $this->seriesRepository->findInLibrary($this->library, $input->series),
            $this->partRepository->findInLibrary($this->library, $input->parts),
        );
    }
}
