<?php

namespace App\AnimeBundle\Controller;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\CoreBundle\Controller\FileManagerTrait;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The file manager of the films library (ANIME_FILM_FOLDER), the twin of ApiFilesController: the folder picker of a
 * films season folder browses it. Every route answers 404 when there is no films library, or when its folder does not
 * exist (it is never created here).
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
        // The file manager adapter would create a missing root: an unmounted disk must stay empty
        $root = $this->roots->root(Library::films);
        if (!is_dir($root)) {
            throw new NotFoundHttpException(sprintf('The films library folder %s does not exist: is the disk mounted?', $root));
        }

        return $root;
    }

}
