<?php

namespace App\AnimeBundle\Controller;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Service\Library\LibraryRoots;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The libraries the "Files" page can browse, each with its own file manager (ApiFilesController for the series,
 * ApiFilmFilesController for the films).
 */
#[IsGranted('ROLE_USER_ANIME', null, 'Access Denied.')]
class ApiFileRootsController extends AbstractController
{
    /**
     * [{key, available}]: the films library is there only when it is configured, and "available" is false when the
     * folder of a library is missing or cannot be read (an unmounted disk). Never a path: the pages know the libraries
     * by their key.
     */
    #[Route('/api/file-roots', name: 'api_file_roots', methods: ['GET'], format: 'json')]
    public function __invoke(LibraryRoots $roots): Response
    {
        return $this->json(array_map(static function (Library $library) use ($roots): array {
            $folder = $roots->root($library);

            return ['key' => $library->value, 'available' => is_dir($folder) && is_readable($folder)];
        }, $roots->enabled()));
    }
}
