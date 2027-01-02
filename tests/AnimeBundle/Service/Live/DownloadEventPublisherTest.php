<?php

namespace App\Tests\AnimeBundle\Service\Live;

use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Model\DownloadProgress;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Service\Live\AnimeTopics;
use App\AnimeBundle\Service\Live\DownloadEventPublisher;
use App\Tests\AnimeBundle\AnimeDownloadTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * The live download events: one "changed" per batch, the failures for the admins, the progress at most once per
 * second, the moment they are published (never inside a web request), and a hub that fails never failing anything.
 */
class DownloadEventPublisherTest extends AnimeDownloadTestCase
{
    /** @var list<Update> */
    private array $published = [];
    private ?\Throwable $hubError = null;
    private RequestStack $requests;
    private BufferingLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->published = [];
        $this->hubError = null;
        $this->requests = new RequestStack();
        $this->logger = new BufferingLogger();
    }

    public function testOneChangedEventPerBatch(): void
    {
        $publisher = $this->publisher();
        $publisher->downloadsChanged([12, 3]);
        $publisher->downloadsChanged([3, 7]);

        $publisher->publishPending();

        self::assertCount(1, $this->published);
        self::assertSame([AnimeTopics::DOWNLOADS], $this->published[0]->getTopics());
        self::assertTrue($this->published[0]->isPrivate());
        self::assertSame(['type' => 'changed', 'ids' => [3, 7, 12]], $this->data(0));
        self::assertFalse($publisher->hasPending());

        $publisher->publishPending();
        self::assertCount(1, $this->published, 'nothing left');
    }

    public function testAFailureGoesToTheAdminsWithTheTitle(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::error_downloading);
        $publisher = $this->publisher();

        $publisher->downloadFailed($download, 'yt-dlp exited with 1');
        $publisher->publishPending();

        self::assertSame([AnimeTopics::DOWNLOAD_FAILURES], $this->published[0]->getTopics());
        self::assertSame([
            'type' => 'failed',
            'id' => $download->getId(),
            'state' => 'error_downloading',
            'episode' => '3',
            'file' => 'Show_Ep_03_SUB_ITA.mp4',
            'title' => 'The Show',
            'error' => 'yt-dlp exited with 1',
        ], $this->data(0));
    }

    public function testInAWebRequestTheEventsWaitForTheEndOfTheRequest(): void
    {
        $publisher = $this->publisher();
        $publisher->downloadsChanged([3]);

        $this->requests->push(Request::create('/api/downloads'));
        $publisher->publishPendingUnlessInRequest();
        self::assertSame([], $this->published, 'the guard was released inside the request');

        $publisher->publishPending();
        self::assertCount(1, $this->published, 'kernel.terminate');
    }

    public function testInAWorkerTheEventsGoOutWhenTheGuardIsReleased(): void
    {
        $publisher = $this->publisher();
        $publisher->downloadsChanged([3]);

        $publisher->publishPendingUnlessInRequest();

        self::assertCount(1, $this->published);
    }

    public function testTheProgressIsPublishedAtMostOncePerSecond(): void
    {
        $publisher = $this->publisher();

        $publisher->publishProgress(3, new DownloadProgress(10.0, '100.00MiB'));
        $publisher->publishProgress(3, new DownloadProgress(11.0, '100.00MiB'));
        $publisher->publishProgress(4, new DownloadProgress(50.0));
        $publisher->publishProgress(3, new DownloadProgress(100.0, '100.00MiB', finished: true));

        self::assertSame([[3, 10], [4, 50], [3, 100]], array_map(fn(int $i): array => [$this->data($i)['id'], $this->data($i)['percent']], array_keys($this->published)), 'per download, the last line always');
        self::assertEquals(['type' => 'progress', 'id' => 3, 'percent' => 10.0, 'total' => '100.00MiB', 'estimated' => false, 'downloaded' => null,
            'speed' => null, 'eta' => null, 'fragment' => null, 'fragments' => null, 'finished' => false], $this->data(0));
    }

    public function testAHubThatFailsNeverFailsAnythingAndOnlyTheProgressPauses(): void
    {
        $this->hubError = new \RuntimeException('Failed to send an update.');
        $publisher = $this->publisher();

        // "changed" is always tried: a lost one would leave a row wrong
        for ($i = 1; $i <= 5; $i++) {
            $publisher->downloadsChanged([$i]);
            $publisher->publishPending();
        }
        self::assertCount(5, $this->logger->cleanLogs());

        // The progress stops trying after FAILURES_BEFORE_PAUSE errors in a row
        for ($i = 1; $i <= DownloadEventPublisher::FAILURES_BEFORE_PAUSE + 2; $i++) {
            $publisher->publishProgress($i, new DownloadProgress(10.0));
        }
        self::assertCount(DownloadEventPublisher::FAILURES_BEFORE_PAUSE, $this->logger->cleanLogs());
    }

    private function publisher(): DownloadEventPublisher
    {
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(function (Update $update): string {
            if ($this->hubError !== null) {
                throw $this->hubError;
            }
            $this->published[] = $update;

            return 'urn:uuid:test';
        });
        $list = $this->createStub(ListAnimeRepository::class);
        $list->method('findOneBy')->willReturnCallback(static fn(array $criteria) => $criteria === ['id' => 7, 'tracker' => 'myanimelist']
            ? new ListAnime()->setId(7)->setTracker('myanimelist')->setTitle('The Show')
            : null);

        return new DownloadEventPublisher($hub, $list, $this->requests, $this->logger);
    }

    /**
     * @return array<string, mixed>
     */
    private function data(int $index): array
    {
        return json_decode($this->published[$index]->getData(), true, 512, JSON_THROW_ON_ERROR);
    }
}
