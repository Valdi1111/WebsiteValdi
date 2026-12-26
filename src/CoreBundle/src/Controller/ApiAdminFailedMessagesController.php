<?php

namespace App\CoreBundle\Controller;

use App\CoreBundle\Security\ApiTokenVoter;
use App\CoreBundle\Service\Admin\FailedMessageManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * API of the failed messages in the background jobs admin page (AdminController), for the super admins only, and not
 * with an API token (ApiTokenVoter::ADMIN_FAILED_MESSAGES).
 */
#[IsGranted('ROLE_SUPER_ADMIN', null, 'Access Denied.')]
#[IsGranted(ApiTokenVoter::ADMIN_FAILED_MESSAGES, null, 'Manage the failed messages from the admin page, not with an API token.')]
#[Route('/api/admin/failed-messages', name: 'api_admin_failed_messages_', format: 'json')]
class ApiAdminFailedMessagesController extends AbstractController
{
    public function __construct(
        private readonly FailedMessageManager $failedMessageManager,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function apiAdminFailedMessagesList(): JsonResponse
    {
        return $this->json($this->failedMessageManager->getViews());
    }

    /**
     * Sends the message back to its queue; 409 when it cannot go back (CannotRetryFailedMessageException).
     */
    #[Route('/{failureTransport}/{id}/retry', name: 'retry', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function apiAdminFailedMessagesRetry(string $failureTransport, string $id): Response
    {
        $this->failedMessageManager->retry($this->findMessage($failureTransport, $id), $failureTransport);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/{failureTransport}/{id}', name: 'delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function apiAdminFailedMessagesDelete(string $failureTransport, string $id): Response
    {
        $this->failedMessageManager->delete($this->findMessage($failureTransport, $id), $failureTransport);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    private function findMessage(string $failureTransport, string $id): Envelope
    {
        return $this->failedMessageManager->find($failureTransport, $id)
            ?? throw new NotFoundHttpException('This message is no longer in the failed queue.');
    }
}
