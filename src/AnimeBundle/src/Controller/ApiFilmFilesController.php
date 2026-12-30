<?php

namespace App\AnimeBundle\Controller;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\CoreBundle\Controller\FileManagerTrait;
use App\CoreBundle\Model\Activity\ActivitySite;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The file manager of the films library (ANIME_FILM_FOLDER), the twin of ApiFilesController: the folder picker of a
 * films season folder browses it. Every route on the library answers 404 when there is no films library, and 503 when
 * its folder does not exist (FileManagerRoot: it is never created here).
 */
#[IsGranted('ROLE_USER_ANIME', null, 'Access Denied.')]
#[Route('/api/film-files', name: 'api_film_files_', format: 'json')]
class ApiFilmFilesController extends AbstractController
{
    use FileManagerTrait;

    public function __construct(
        private readonly LibraryRoots $roots,
    )
    {
    }

    protected function getBaseFolder(): string
    {
        if (!$this->roots->isEnabled(Library::films)) {
            throw new NotFoundHttpException('There is no films library (ANIME_FILM_FOLDER is empty).');
        }

        return $this->roots->root(Library::films);
    }

    protected function getFileManagerKey(): string
    {
        return 'anime_films';
    }

    protected function getFileManagerWriteRole(): ?string
    {
        return 'ROLE_ADMIN_ANIME';
    }

    protected function getFileManagerSite(): ActivitySite
    {
        return ActivitySite::Anime;
    }

    protected function getFileManagerAddress(): string
    {
        return '/files/films';
    }

}
