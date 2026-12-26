<?php

namespace App\CoreBundle\Controller;

use App\CoreBundle\Security\ApiTokenVoter;
use App\CoreBundle\Service\Admin\ScheduledTaskManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * API of the scheduled tasks in the background jobs admin page (AdminController), for the super admins only, and not
 * with an API token (ApiTokenVoter::ADMIN_BACKGROUND_JOBS).
 */
#[IsGranted('ROLE_SUPER_ADMIN', null, 'Access Denied.')]
#[IsGranted(ApiTokenVoter::ADMIN_BACKGROUND_JOBS, null, 'Manage the background jobs from the admin page, not with an API token.')]
#[Route('/api/admin/background-jobs/schedule', name: 'api_admin_background_jobs_schedule_', format: 'json')]
class ApiAdminScheduleController extends AbstractController
{
    public function __construct(
        private readonly ScheduledTaskManager $scheduledTaskManager,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function apiAdminScheduleList(): JsonResponse
    {
        return $this->json($this->scheduledTaskManager->getViews());
    }

    /**
     * Queues the task now, for a worker.
     */
    #[Route('/{schedule}/{id}/run', name: 'run', methods: ['POST'])]
    public function apiAdminScheduleRun(string $schedule, string $id): Response
    {
        $task = $this->scheduledTaskManager->find($schedule, $id)
            ?? throw new NotFoundHttpException('This task is no longer in the schedule.');
        $this->scheduledTaskManager->run($schedule, $task);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
