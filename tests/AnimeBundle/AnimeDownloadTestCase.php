<?php

namespace App\Tests\AnimeBundle;

use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\EpisodeDownloadAttempt;
use App\AnimeBundle\Entity\EpisodeDownloadTracker;
use App\AnimeBundle\Message\EpisodeDownloadMessage;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Service\AnimeLibraryGuard;
use App\AnimeBundle\Service\AnimeStorage;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Shared helpers of the anime download tests: a real library in a temporary folder, real flock locks in a temporary
 * folder, a recording message bus and entity builders (ids are set by reflection, as Doctrine would).
 */
abstract class AnimeDownloadTestCase extends TestCase
{
    protected string $libraryDir;
    /** The films library of the tests that need one ("films" next to "library"; not created: a test makes it) */
    protected ?string $filmDir = null;
    protected string $lockDir;
    protected AnimeStorage $storage;
    protected AnimeLibraryGuard $guard;
    protected MessageBusInterface $bus;

    /** @var list<array{attemptId: int, delayMs: ?int}> */
    protected array $dispatched = [];

    /** Locks held "by another process" in a test (a separate flock store on the same folder) */
    private array $foreignLocks = [];

    private int $nextId = 1000;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/anime-test-' . bin2hex(random_bytes(6));
        $this->libraryDir = $base . '/library';
        $this->lockDir = $base . '/locks';
        new Filesystem()->mkdir([$this->libraryDir, $this->lockDir]);

        $this->storage = new AnimeStorage(new LibraryRoots($this->libraryDir));
        $this->guard = new AnimeLibraryGuard(new LockFactory(new FlockStore($this->lockDir)));

        $this->dispatched = [];
        $this->bus = new class($this->dispatched) implements MessageBusInterface {
            public function __construct(private array &$dispatched)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $delay = null;
                foreach ($stamps as $stamp) {
                    if ($stamp instanceof DelayStamp) {
                        $delay = $stamp->getDelay();
                    }
                }
                \assert($message instanceof EpisodeDownloadMessage);
                $this->dispatched[] = ['attemptId' => $message->getAttemptId(), 'delayMs' => $delay];

                return new Envelope($message, $stamps);
            }
        };
    }

    protected function tearDown(): void
    {
        foreach ($this->foreignLocks as $lock) {
            $lock->release();
        }
        $this->foreignLocks = [];
        new Filesystem()->remove(dirname($this->libraryDir));
    }

    /**
     * Hold the lock of a download as another process would (a worker or an orphan yt-dlp).
     */
    protected function holdDownloadLock(int $downloadId): SharedLockInterface
    {
        $lock = new LockFactory(new FlockStore($this->lockDir))->createLock(sprintf(AnimeLibraryGuard::DOWNLOAD_RESOURCE, $downloadId), null);
        self::assertTrue($lock->acquire(false));
        $this->foreignLocks[] = $lock;

        return $lock;
    }

    protected function holdGuard(): SharedLockInterface
    {
        $lock = new LockFactory(new FlockStore($this->lockDir))->createLock(AnimeLibraryGuard::GUARD_RESOURCE, null);
        self::assertTrue($lock->acquire(false));
        $this->foreignLocks[] = $lock;

        return $lock;
    }

    protected function writeFile(string $folder, string $file, string $content = 'video'): void
    {
        new Filesystem()->dumpFile($this->libraryDir . $folder . '/' . $file, $content);
    }

    protected function readFile(string $folder, string $file): ?string
    {
        $path = $this->libraryDir . $folder . '/' . $file;

        return is_file($path) ? file_get_contents($path) : null;
    }

    /**
     * A stored download (with an id) of series myanimelist:$malId, with one attempt per given state.
     *
     * @param list<EpisodeDownloadState> $attemptStates
     */
    protected function storedDownload(
        int                  $malId,
        string               $originalEpisode,
        EpisodeDownloadState $state,
        string               $provider = 'animeworld',
        ?string              $episodeUrl = null,
        ?string              $folder = '/Show/Stagione 1',
        ?string              $file = null,
        array                $attemptStates = [],
    ): EpisodeDownload {
        $file ??= 'Show_Ep_' . str_pad($originalEpisode, 2, '0', STR_PAD_LEFT) . '_SUB_ITA.mp4';
        $download = new EpisodeDownload()
            ->setProvider($provider)
            ->setEpisodeUrl($episodeUrl ?? "/play/show.abc/ep$originalEpisode")
            ->setOriginalEpisode($originalEpisode)
            ->setEpisode($originalEpisode)
            ->setFolder($folder)
            ->setOriginalFile($file)
            ->setFile($file)
            ->setDownloadUrl('https://cdn.example/' . $file)
            ->setState($state)
            // Accepted for its series a day ago, unless refused
            ->setAcceptedAt($state->isRejected() ? null : new \DateTime('-1 day'));
        $this->setId($download, $this->nextId++);
        $download->addTracker(new EpisodeDownloadTracker()->setTracker('myanimelist')->setTrackerId($malId)->setIsTrigger(true));

        foreach ($attemptStates ?: [$state] as $attemptState) {
            $this->addStoredAttempt($download, $attemptState);
        }

        return $download;
    }

    protected function addStoredAttempt(EpisodeDownload $download, EpisodeDownloadState $state, int $retryIndex = 0): EpisodeDownloadAttempt
    {
        $attempt = new EpisodeDownloadAttempt()->setState($state)->setRetryIndex($retryIndex);
        $this->setId($attempt, $this->nextId++);
        $download->addAttempt($attempt);

        return $attempt;
    }

    protected function setId(object $entity, int $id): void
    {
        new \ReflectionProperty($entity, 'id')->setValue($entity, $id);
    }

    /** @var list<object> entities persisted through entityManager() */
    protected array $persisted = [];
    protected int $flushes = 0;

    /**
     * An entity manager stub: persist() is recorded, flush() gives ids to the new downloads and attempts (of the
     * persisted downloads and of $known ones), refresh() and clear() do nothing.
     */
    /** Called after every flush of entityManager(), like a Doctrine postFlush listener (e.g. the live events) */
    protected ?\Closure $afterFlush = null;

    protected function entityManager(EpisodeDownload ...$known): EntityManagerInterface
    {
        $this->persisted = [];
        $this->flushes = 0;
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });
        $em->method('flush')->willReturnCallback(function () use ($known): void {
            $this->flushes++;
            $downloads = array_filter($this->persisted, static fn(object $e) => $e instanceof EpisodeDownload);
            $this->flushIds(...$downloads, ...$known);
            // Other generated ids (e.g. season folder operations)
            foreach ($this->persisted as $entity) {
                if (!$entity instanceof EpisodeDownload && property_exists($entity, 'id')
                    && new \ReflectionProperty($entity, 'id')->getValue($entity) === null) {
                    $this->setId($entity, $this->nextId++);
                }
            }
            if ($this->afterFlush !== null) {
                ($this->afterFlush)();
            }
        });

        return $em;
    }

    /**
     * @return list<EpisodeDownload>
     */
    protected function persistedDownloads(): array
    {
        return array_values(array_filter($this->persisted, static fn(object $e) => $e instanceof EpisodeDownload));
    }

    /**
     * Give an id to every attempt created without one (as a flush would).
     */
    protected function flushIds(EpisodeDownload ...$downloads): void
    {
        foreach ($downloads as $download) {
            if ($download->getId() === null) {
                $this->setId($download, $this->nextId++);
            }
            foreach ($download->getAttempts() as $attempt) {
                if ($attempt->getId() === null) {
                    $this->setId($attempt, $this->nextId++);
                }
            }
        }
    }
}
