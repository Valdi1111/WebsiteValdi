<?php

namespace App\AnimeBundle\Service\Live;

use App\AnimeBundle\Event\AnimeLibraryGuardReleasedEvent;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;

/**
 * When the live download events are published (DownloadEventPublisher, see the bundle README, "Live downloads"):
 * - the library guard released: at once in a console command or a worker (a download claimed by the worker shows up
 *   as running right away, not when yt-dlp ends); in a web request, nothing yet;
 * - kernel.terminate: the web request's events, once its response is sent;
 * - console.terminate and the end of every Messenger message: whatever is left, for changes made without the guard.
 */
readonly class DownloadLiveListener
{
    public function __construct(private DownloadEventPublisher $publisher)
    {
    }

    #[AsEventListener(AnimeLibraryGuardReleasedEvent::class)]
    public function onGuardReleased(): void
    {
        $this->publisher->publishPendingUnlessInRequest();
    }

    #[AsEventListener(KernelEvents::TERMINATE)]
    #[AsEventListener(ConsoleEvents::TERMINATE)]
    #[AsEventListener(WorkerMessageHandledEvent::class)]
    #[AsEventListener(WorkerMessageFailedEvent::class)]
    public function onEnd(): void
    {
        $this->publisher->publishPending();
    }
}
