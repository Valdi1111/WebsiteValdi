<?php

namespace App\MangaBundle\Controller;

use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\CoreBundle\Controller\FileManagerTrait;
use App\CoreBundle\Model\Activity\ActivitySite;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The file manager of a library. Every route answers 503 when its folder is not there.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_USER_MANGA', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/files', name: 'api_libraries_id_files_', requirements: ['library' => '\d+'], format: 'json')]
class ApiFilesController extends AbstractController
{
    use FileManagerTrait;
    use LibraryRouteTrait;

    protected function getBaseFolder(): string
    {
        return $this->library->getBasePath();
    }

    protected function getFileManagerKey(): string
    {
        return 'manga:' . $this->library->getId();
    }

    protected function getFileManagerWriteRole(): ?string
    {
        return 'ROLE_ADMIN_MANGA';
    }

    protected function getFileManagerSite(): ActivitySite
    {
        return ActivitySite::Manga;
    }

    protected function getFileManagerAddress(): string
    {
        return "/libraries/{$this->library->getId()}/files";
    }

    protected function getFileManagerLibrary(): array
    {
        return ['id' => (int) $this->library->getId(), 'name' => $this->library->getName()];
    }
}
