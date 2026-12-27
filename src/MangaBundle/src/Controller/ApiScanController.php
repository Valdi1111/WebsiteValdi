<?php

namespace App\MangaBundle\Controller;

use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\ScanProgress;
use App\MangaBundle\Service\ScanStarter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Scan" of the admins, for one library.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/scan', name: 'api_libraries_id_scan_', requirements: ['library' => '\d+'], format: 'json')]
class ApiScanController extends AbstractController
{
    use LibraryRouteTrait;

    /**
     * {scan}: the last scan (ScanProgress), null when there was none in the last day. The page asks again while its
     * status is "queued" or "running".
     */
    #[Route('', name: 'get', methods: ['GET'])]
    public function get(ScanProgress $progress): Response
    {
        return $this->json(['scan' => $progress->of($this->library)->get()]);
    }

    /**
     * Queues a scan and answers its state: the one already waiting or running, if any. 503 when the folder is not
     * there.
     */
    #[Route('', name: 'start', methods: ['POST'])]
    public function start(MangaFolder $folder, ScanStarter $starter): Response
    {
        $folder->getRoot($this->library);

        return $this->json(['scan' => $starter->start($this->library)], Response::HTTP_ACCEPTED);
    }
}
