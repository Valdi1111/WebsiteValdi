<?php

namespace App\MangaBundle\Controller;

use App\MangaBundle\Service\Release\ReleaseCheckProgress;
use App\MangaBundle\Service\SeriesView;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The volumes to come of every series, and "Check new volumes" of the admins: the same command that runs at night, on the
 * core_async worker.
 */
#[IsGranted('ROLE_USER_MANGA', null, 'Access Denied.')]
#[Route('/api/releases', name: 'api_releases_', format: 'json')]
class ApiReleasesController extends AbstractController
{
    public function __construct(private readonly ReleaseCheckProgress $progress)
    {
    }

    /**
     * {upcoming_volumes}: by date, each with its series.
     */
    #[Route('', name: 'get', methods: ['GET'])]
    public function get(SeriesView $view): Response
    {
        return $this->json(['upcoming_volumes' => $view->upcomingVolumes()]);
    }

    /**
     * {check}: the last check (ReleaseCheckProgress), null when there was none in the last day. The page asks again while
     * its status is "queued" or "running".
     */
    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/check', name: 'check', methods: ['GET'])]
    public function check(): Response
    {
        return $this->json(['check' => $this->progress->get()]);
    }

    /**
     * Queues a check of every series and answers its state: the one already waiting or running, if any.
     */
    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/check', name: 'check_start', methods: ['POST'])]
    public function start(MessageBusInterface $bus): Response
    {
        if (!$this->progress->isActive()) {
            $this->progress->queue();
            // Not tried again by the queue: a failed check is shown by the page, and the button starts a new one
            $bus->dispatch(new RunCommandMessage('manga:releases:check', throwOnFailure: false), [new TransportNamesStamp('core_async')]);
        }

        return $this->json(['check' => $this->progress->get()], Response::HTTP_ACCEPTED);
    }
}
