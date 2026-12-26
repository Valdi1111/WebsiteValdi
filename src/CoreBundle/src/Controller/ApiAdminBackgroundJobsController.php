<?php

namespace App\CoreBundle\Controller;

use App\CoreBundle\Model\Admin\BackgroundJobsView;
use App\CoreBundle\Security\ApiTokenVoter;
use App\CoreBundle\Service\Admin\FailedMessageManager;
use App\CoreBundle\Service\Admin\MessageQueueReader;
use App\CoreBundle\Service\Admin\WorkerManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * API of the workers and the queues in the background jobs admin page (AdminController), for the super admins only, and
 * not with an API token (ApiTokenVoter::ADMIN_BACKGROUND_JOBS).
 */
#[IsGranted('ROLE_SUPER_ADMIN', null, 'Access Denied.')]
#[IsGranted(ApiTokenVoter::ADMIN_BACKGROUND_JOBS, null, 'Manage the background jobs from the admin page, not with an API token.')]
#[Route('/api/admin/background-jobs', name: 'api_admin_background_jobs_', format: 'json')]
class ApiAdminBackgroundJobsController extends AbstractController
{
    public function __construct(
        private readonly WorkerManager $workerManager,
        private readonly MessageQueueReader $messageQueueReader,
        private readonly FailedMessageManager $failedMessageManager,
    ) {
    }

    #[Route('', name: 'overview', methods: ['GET'])]
    public function apiAdminBackgroundJobsOverview(): JsonResponse
    {
        $workers = $this->workerManager->getViews();
        $failed = $this->failedMessageManager->countByQueue();

        return $this->json(new BackgroundJobsView(
            $workers,
            $this->messageQueueReader->getViews($workers, $failed),
            array_sum($failed),
        ));
    }

    #[Route('/workers/{name}/restart', name: 'worker_restart', methods: ['POST'])]
    public function apiAdminBackgroundJobsWorkerRestart(string $name): Response
    {
        $program = $this->workerManager->findProgram($name)
            ?? throw new NotFoundHttpException('This worker is not in programs.list.');
        $this->workerManager->restart($program);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
