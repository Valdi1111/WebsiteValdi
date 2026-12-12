<?php

namespace App\Tests\AnimeBundle\Service\Live;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Service\Live\DownloadChangeCollector;
use App\AnimeBundle\Service\Live\DownloadEventPublisher;
use App\Tests\AnimeBundle\AnimeDownloadTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * The downloads a flush changes, collected for the live events: the download itself, the download of a changed
 * attempt, a new download once it has its id, and nothing from a flush that failed.
 */
class DownloadChangeCollectorTest extends AnimeDownloadTestCase
{
    /** @var list<array<string, mixed>> */
    private array $published = [];

    public function testTheDownloadsOfAFlushAreTold(): void
    {
        [$collector, $publisher] = $this->collector();
        $updated = $this->storedDownload(7, '3', EpisodeDownloadState::completed);
        $retried = $this->storedDownload(7, '4', EpisodeDownloadState::error_downloading);
        $new = new EpisodeDownload();

        $collector->onFlush($this->onFlush(insertions: [$new, $retried->getLastAttempt()], updates: [$updated]));
        // The flush gives the new download its id
        $this->setId($new, 500);
        $collector->postFlush(new PostFlushEventArgs($this->createStub(EntityManagerInterface::class)));
        $publisher->publishPending();

        // Sorted ids: the new download (500) and the two stored ones
        self::assertSame([['type' => 'changed', 'ids' => [500, $updated->getId(), $retried->getId()]]], $this->published);
    }

    public function testAFailedFlushTellsNothing(): void
    {
        [$collector, $publisher] = $this->collector();
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::completed);

        // onFlush, then the flush throws: no postFlush. The next flush changes nothing about downloads
        $collector->onFlush($this->onFlush(updates: [$download]));
        $collector->onFlush($this->onFlush());
        $collector->postFlush(new PostFlushEventArgs($this->createStub(EntityManagerInterface::class)));
        $publisher->publishPending();

        self::assertSame([], $this->published);
    }

    /**
     * @return array{0: DownloadChangeCollector, 1: DownloadEventPublisher}
     */
    private function collector(): array
    {
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(function (Update $update): string {
            $this->published[] = json_decode($update->getData(), true);

            return 'urn:uuid:test';
        });
        $publisher = new DownloadEventPublisher($hub, $this->createStub(ListAnimeRepository::class), new RequestStack());

        return [new DownloadChangeCollector($publisher), $publisher];
    }

    /**
     * @param list<object> $insertions
     * @param list<object> $updates
     */
    private function onFlush(array $insertions = [], array $updates = []): OnFlushEventArgs
    {
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getScheduledEntityInsertions')->willReturn($insertions);
        $unitOfWork->method('getScheduledEntityUpdates')->willReturn($updates);
        $unitOfWork->method('getScheduledEntityDeletions')->willReturn([]);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);

        return new OnFlushEventArgs($entityManager);
    }
}
