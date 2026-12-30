<?php

namespace App\CoreBundle\Controller;

use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityLog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The operations of a site for its panel, which only its admins see (see src/CoreBundle/src/Service/Activity/README.md).
 */
#[IsGranted('ROLE_USER', null, 'Access Denied.')]
#[Route('/api/activity/{site}', name: 'api_activity_', format: 'json')]
class ApiActivityController extends AbstractController
{
    /**
     * {activities}: the ones that wait or run, then the last run of each operation that ended (ActivityLog).
     */
    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request, ActivitySite $site, ActivityLog $log): JsonResponse
    {
        $this->open($request, $site);

        return $this->json(['activities' => $log->find($site)]);
    }

    /**
     * {groups}: the details of a run that ended. 404 when it has none, or is not kept any more.
     */
    #[Route('/{id}', name: 'details', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function details(Request $request, ActivitySite $site, string $id, ActivityLog $log): JsonResponse
    {
        $this->open($request, $site);

        return $this->json(['groups' => $log->details($site, $id) ?? throw $this->createNotFoundException('The details of this operation are not kept any more.')]);
    }

    /**
     * Stops a run that waits, or asks the worker to stop the one that goes on. 409 when it is over, or has no "Stop".
     */
    #[Route('/{id}/stop', name: 'stop', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function stop(Request $request, ActivitySite $site, string $id, ActivityLog $log): JsonResponse
    {
        $this->open($request, $site);
        if (!$log->stop($site, $id)) {
            throw new ConflictHttpException('This operation is over, or cannot be stopped.');
        }

        return $this->json([]);
    }

    private function open(Request $request, ActivitySite $site): void
    {
        $this->denyAccessUnlessGranted($site->adminRole(), null, 'Access Denied.');
        // The session is locked while a request uses it (PdoSessionHandler), and a page without live updates asks every
        // 2 seconds
        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }
    }
}
