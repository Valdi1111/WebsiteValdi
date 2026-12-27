<?php

namespace App\MangaBundle\Controller;

use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\ScanProgress;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Scan" of the admins: the same command that runs at night, on the core_async worker.
 */
#[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
#[Route('/api/scan', name: 'api_scan_', format: 'json')]
class ApiScanController extends AbstractController
{
    public function __construct(private readonly ScanProgress $progress)
    {
    }

    /**
     * {scan}: the last scan (ScanProgress), null when there was none in the last day. The page asks again while its
     * status is "queued" or "running".
     */
    #[Route('', name: 'get', methods: ['GET'])]
    public function get(): Response
    {
        return $this->json(['scan' => $this->progress->get()]);
    }

    /**
     * Queues a scan and answers its state: the one already waiting or running, if any. 503 when the folder is not
     * configured or not there.
     */
    #[Route('', name: 'start', methods: ['POST'])]
    public function start(MangaFolder $folder, MessageBusInterface $bus): Response
    {
        $folder->getRoot();
        if (!$this->progress->isActive()) {
            $this->progress->queue();
            // Not tried again by the queue: a failed scan is shown by the page, and the button starts a new one
            $bus->dispatch(new RunCommandMessage('manga:scan', throwOnFailure: false), [new TransportNamesStamp('core_async')]);
        }

        return $this->json(['scan' => $this->progress->get()], Response::HTTP_ACCEPTED);
    }
}
