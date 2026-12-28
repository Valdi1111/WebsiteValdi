<?php

namespace App\MangaBundle\Controller;

use App\MangaBundle\Service\CoverProgress;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * How far the covers of the volumes and the chapters are, for every library.
 */
#[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
#[Route('/api/covers', name: 'api_covers', methods: ['GET'], format: 'json')]
class ApiCoversController extends AbstractController
{
    /**
     * {covers}: the last run (CoverProgress), null when none was needed in the last day. The page asks again while its
     * status is "queued" or "running".
     */
    public function __invoke(CoverProgress $progress): Response
    {
        return $this->json(['covers' => $progress->get()]);
    }
}
