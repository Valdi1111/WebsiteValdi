<?php

namespace App\AnimeBundle\Controller;

use App\CoreBundle\Controller\FileManagerTrait;
use App\CoreBundle\Model\Activity\ActivitySite;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER_ANIME', null, 'Access Denied.')]
#[Route('/api/files', name: 'api_files_', format: 'json')]
class ApiFilesController extends AbstractController
{
    use FileManagerTrait;

    public function __construct(
        #[Autowire(param: 'anime.base_folder')]
        private readonly string $baseFolder)
    {
    }

    protected function getBaseFolder(): string
    {
        return $this->baseFolder;
    }

    protected function getFileManagerKey(): string
    {
        return 'anime';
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
        return '/files/series';
    }

}
