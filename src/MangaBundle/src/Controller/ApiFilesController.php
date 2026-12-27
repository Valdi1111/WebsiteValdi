<?php

namespace App\MangaBundle\Controller;

use App\CoreBundle\Controller\FileManagerTrait;
use App\MangaBundle\Service\MangaFolder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The file manager of the manga folder. Every route answers 503 when it is not configured or not there.
 */
#[IsGranted('ROLE_USER_MANGA', null, 'Access Denied.')]
#[Route('/api/files', name: 'api_files_', format: 'json')]
class ApiFilesController extends AbstractController
{
    use FileManagerTrait;

    public function __construct(private readonly MangaFolder $folder)
    {
    }

    protected function getBaseFolder(): string
    {
        return $this->folder->getPath();
    }

    protected function getFileManagerKey(): string
    {
        return 'manga';
    }

    protected function getFileManagerWriteRole(): ?string
    {
        return 'ROLE_ADMIN_MANGA';
    }
}
