<?php

namespace App\MangaBundle\Controller;

use App\CoreBundle\Model\Library\LibraryEditInput;
use App\CoreBundle\Model\Library\LibraryFoldersQuery;
use App\CoreBundle\Model\Library\LibraryInput;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\LibrarySummary;
use App\MangaBundle\Repository\LibraryRepository;
use App\MangaBundle\Service\LibraryManager;
use App\MangaBundle\Service\ScanStarter;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The libraries themselves; everything inside one is under /api/libraries/{library}. The readers get the list and the
 * library of a series or a part, the manga admins add, rename and delete libraries (LibraryManager, whose refusals reach
 * the page with their message).
 */
#[IsGranted('ROLE_USER_MANGA', null, 'Access Denied.')]
#[Route('/api', name: 'api_', format: 'json')]
class ApiLibrariesController extends AbstractController
{
    /**
     * Every library by name, with its count; its folder on the server only for the manga admins.
     */
    #[Route('/libraries', name: 'libraries', methods: ['GET'])]
    public function list(LibraryRepository $libraryRepository): Response
    {
        return $this->json($libraryRepository->findSummaries(), context: [
            'groups' => $this->isGranted('ROLE_ADMIN_MANGA')
                ? [LibrarySummary::GROUP, LibrarySummary::ADMIN_GROUP]
                : [LibrarySummary::GROUP],
        ]);
    }

    /**
     * What the "Manage libraries" drawer needs (LibraryOverview).
     */
    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/libraries/manage', name: 'libraries_manage', methods: ['GET'])]
    public function manage(LibraryManager $manager): Response
    {
        return $this->json($manager->overview(), context: ['groups' => [LibrarySummary::GROUP, LibrarySummary::ADMIN_GROUP]]);
    }

    /**
     * The folders right inside {folder}, to choose the one of a new library level by level: {folders: [{path,
     * contains_library}]}. 400 for a folder that is not below the allowed ones, as when it is added.
     */
    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/libraries/folders', name: 'libraries_folders', methods: ['GET'])]
    public function folders(#[MapQueryString] LibraryFoldersQuery $query, LibraryManager $manager): Response
    {
        return $this->json(['folders' => $manager->foldersIn($query->folder)], context: ['groups' => [LibrarySummary::ADMIN_GROUP]]);
    }

    /**
     * Adds a library on a folder of the server and starts its first scan: 400 for a folder that cannot be one, 409 when
     * the name or the folder is taken.
     */
    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/libraries', name: 'libraries_add', methods: ['POST'])]
    public function add(#[MapRequestPayload] LibraryInput $input, LibraryManager $manager, ScanStarter $scanStarter): Response
    {
        $library = $manager->create($input->name, $input->folder);
        $scanStarter->start($library);

        return $this->json(['id' => $library->getId()]);
    }

    /**
     * Renames a library: 409 for the name of another one.
     */
    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/libraries/{library}', name: 'libraries_id_edit', requirements: ['library' => '\d+'], methods: ['PUT'])]
    public function edit(
        #[MapEntity(message: 'Library not found.')] Library $library,
        #[MapRequestPayload] LibraryEditInput               $input,
        LibraryManager                                      $manager,
    ): Response {
        $manager->rename($library, $input->name);

        return $this->json(['id' => $library->getId()]);
    }

    /**
     * Deletes a library with its series and the progress of every user; its folder stays as it is.
     */
    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/libraries/{library}', name: 'libraries_id_delete', requirements: ['library' => '\d+'], methods: ['DELETE'])]
    public function delete(#[MapEntity(message: 'Library not found.')] Library $library, LibraryManager $manager): Response
    {
        // The entity has no id left once it is deleted
        $id = $library->getId();
        $manager->delete($library);

        return $this->json(['id' => $id]);
    }

    /**
     * The library of a series, for the addresses without one ("/series/12", from before there were libraries).
     */
    #[Route('/series/{series}/library', name: 'series_id_library', requirements: ['series' => '\d+'], methods: ['GET'])]
    public function ofSeries(#[MapEntity(message: 'Series not found.')] Series $series): Response
    {
        return $this->json(['library_id' => $series->getLibraryId() ?? throw MangaException::notFound('It is in no library.')]);
    }

    /**
     * The library of a part, for "/parts/12" in the same way.
     */
    #[Route('/parts/{part}/library', name: 'parts_id_library', requirements: ['part' => '\d+'], methods: ['GET'])]
    public function ofPart(#[MapEntity(message: 'Part not found.')] Part $part): Response
    {
        return $this->ofSeries($part->getSeries());
    }
}
