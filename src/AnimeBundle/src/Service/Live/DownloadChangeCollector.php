<?php

namespace App\AnimeBundle\Service\Live;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\EpisodeDownloadAttempt;
use App\AnimeBundle\Entity\EpisodeDownloadTracker;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;

/**
 * Collects the downloads that a flush changes, for the live download events (DownloadEventPublisher, see the bundle
 * README, "Live downloads"): every place that changes a download (worker, manager, home check, socket, season folder
 * operations and their recovery, relink, removed marks) goes through a flush, so none of them has to call the
 * publisher.
 *
 * - onFlush: the downloads inserted, updated or deleted, and the downloads of the attempts and tracker rows that
 *   changed. New downloads have no id yet: they are kept as objects.
 * - postFlush (only after a successful flush): their ids go to the publisher. A flush that fails sends nothing; what
 *   it collected is dropped at the next onFlush or clear().
 *
 * The event only means "read these downloads again": a duplicate is harmless. Never throws: the live events must not
 * break a flush.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
#[AsDoctrineListener(event: Events::onClear)]
class DownloadChangeCollector
{
    /** @var array<int, EpisodeDownload> by object id */
    private array $downloads = [];

    /** @var array<int, true> ids known before the flush (updates and deletions) */
    private array $ids = [];

    public function __construct(private readonly DownloadEventPublisher $publisher)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $this->downloads = [];
        $this->ids = [];
        try {
            $unitOfWork = $args->getObjectManager()->getUnitOfWork();
            $entities = [
                ...$unitOfWork->getScheduledEntityInsertions(),
                ...$unitOfWork->getScheduledEntityUpdates(),
                ...$unitOfWork->getScheduledEntityDeletions(),
            ];
            foreach ($entities as $entity) {
                $download = match (true) {
                    $entity instanceof EpisodeDownload => $entity,
                    $entity instanceof EpisodeDownloadAttempt => $entity->getEpisodeDownload(),
                    $entity instanceof EpisodeDownloadTracker => $entity->getEpisodeDownload(),
                    default => null,
                };
                if ($download === null) {
                    continue;
                }
                if ($download->getId() !== null) {
                    // Deleted entities may lose their id in the flush
                    $this->ids[$download->getId()] = true;
                } else {
                    $this->downloads[spl_object_id($download)] = $download;
                }
            }
        } catch (\Throwable) {
            // The live events must never break a flush
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $ids = $this->ids;
        foreach ($this->downloads as $download) {
            if ($download->getId() !== null) {
                $ids[$download->getId()] = true;
            }
        }
        $this->downloads = [];
        $this->ids = [];
        if ($ids !== []) {
            $this->publisher->downloadsChanged(array_keys($ids));
        }
    }

    public function onClear(): void
    {
        $this->downloads = [];
        $this->ids = [];
    }
}
