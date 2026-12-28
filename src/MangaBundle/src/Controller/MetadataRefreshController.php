<?php

namespace App\MangaBundle\Controller;

use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\MangaBundle\Model\Api\MetadataRefreshInput;
use App\MangaBundle\Service\MetadataRefreshProgress;
use App\MangaBundle\Service\MetadataRefreshStarter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Refresh metadata" of the admins, for a library, or some series or parts of it.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/metadata/refresh', name: 'api_libraries_id_metadata_refresh_', requirements: ['library' => '\d+'], format: 'json')]
class MetadataRefreshController extends AbstractController
{
    use LibraryRouteTrait;

    public function __construct(private readonly MetadataRefreshProgress $progress)
    {
    }

    /**
     * {refresh}: the last refresh (MetadataRefreshProgress), null when there was none in the last day. The page asks
     * again while its status is "queued" or "running".
     */
    #[Route('', name: 'get', methods: ['GET'])]
    public function get(): Response
    {
        return $this->json(['refresh' => $this->progress->of($this->library)->summary()]);
    }

    /**
     * Queues a refresh, or adds to the one waiting or running, and answers its state.
     */
    #[Route('', name: 'start', methods: ['POST'])]
    public function start(#[MapRequestPayload] MetadataRefreshInput $input, MetadataRefreshStarter $starter): Response
    {
        $starter->start($this->library, $input->series, $input->parts, $input->replaceLocked);

        return $this->json(['refresh' => $this->progress->of($this->library)->summary()], Response::HTTP_ACCEPTED);
    }
}
