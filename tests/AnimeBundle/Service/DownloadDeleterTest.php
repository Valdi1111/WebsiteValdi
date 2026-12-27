<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\EpisodeRelease;
use App\AnimeBundle\Exception\DownloadActionException;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\EpisodeReleaseRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\AnimeFolderResolver;
use App\AnimeBundle\Service\AnimeProviderLocator;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\AnimeTrackerLocator;
use App\AnimeBundle\Service\AutomaticDownloadFilter;
use App\AnimeBundle\Service\DownloadRetryPolicy;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\Library\DownloadDeleter;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Service\Library\LibraryScanner;
use App\AnimeBundle\Service\Reorganization\LibraryFiles;
use App\Tests\AnimeBundle\AnimeDownloadTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Deleting a download: what happens to its file, its partial files and the pages the home check remembers.
 */
class DownloadDeleterTest extends AnimeDownloadTestCase
{
    private const string SEASON = '/Show/Stagione 1';
    private const string FILE = 'Show_Ep_03_SUB_ITA.mp4';

    /** @var list<object> */
    private array $removed = [];
    private ?EpisodeRelease $release = null;

    protected function setUp(): void
    {
        parent::setUp();
        new Filesystem()->mkdir($this->libraryDir . '/0000-temp');
        $this->writeFile(self::SEASON, self::FILE);
        $this->writeFile(self::SEASON, 'Show_Ep_04_SUB_ITA.mp4');
    }

    public function testTheFileStaysByDefaultAndThePartialFilesGo(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::error_downloading, attemptStates: [EpisodeDownloadState::completed, EpisodeDownloadState::error_downloading]);
        $this->writeFile(self::SEASON, EpisodeDownloadManager::redownloadName($download) . '.part');

        $this->deleter($download)->delete($download, false);

        self::assertSame([$download], $this->removed);
        self::assertSame([self::FILE, 'Show_Ep_04_SUB_ITA.mp4'], $this->names());
    }

    /** Also the old file of a redownload that is still queued */
    #[TestWith([EpisodeDownloadState::completed])]
    #[TestWith([EpisodeDownloadState::created])]
    public function testTheFileIsDeletedWhenAsked(EpisodeDownloadState $state): void
    {
        $download = $this->storedDownload(7, '3', $state, attemptStates: [EpisodeDownloadState::completed, $state]);

        $this->deleter($download)->delete($download, true);

        self::assertSame([$download], $this->removed);
        self::assertSame(['Show_Ep_04_SUB_ITA.mp4'], $this->names());
    }

    public function testADownloadWithoutAFileOnDiskIsDeletedAnyway(): void
    {
        $download = $this->storedDownload(7, '5', EpisodeDownloadState::cancelled);

        $this->deleter($download)->delete($download, true);

        self::assertSame([$download], $this->removed);
    }

    public function testTheHomeCheckRemembersThePageAndTheEpisode(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::completed, episodeUrl: '/play/show.abc/three');

        $this->deleter($download)->delete($download, false);

        $release = $this->persisted[0];
        self::assertInstanceOf(EpisodeRelease::class, $release);
        self::assertSame(['animeworld', '/play/show.abc/three', '3'], [$release->getProvider(), $release->getEpisodeUrl(), $release->getDeletedEpisode()]);

        // Already recorded by the home check: the page is unique
        $this->release = new EpisodeRelease()->setProvider('animeworld')->setEpisodeUrl('/play/show.abc/three');
        $this->deleter($download)->delete($download, false);
        self::assertSame([], $this->persisted);
        self::assertSame('3', $this->release->getDeletedEpisode());
    }

    /** A refused download is not the one of the episode, and the dubbed episode is not the subtitled one */
    #[TestWith([EpisodeDownloadState::cancelled, self::FILE, ['myanimelist', 7]])]
    #[TestWith([EpisodeDownloadState::error_starting, null, ['myanimelist', 7]])]
    #[TestWith([EpisodeDownloadState::completed, 'Show_Ep_03_ITA.mp4', [null, null]])]
    #[TestWith([EpisodeDownloadState::rejected_provider, self::FILE, [null, null]])]
    public function testTheOtherProvidersRememberTheEpisodeOfTheSeries(EpisodeDownloadState $state, ?string $originalFile, array $series): void
    {
        $download = $this->storedDownload(7, '3', $state)->setOriginalFile($originalFile);

        $this->deleter($download)->delete($download, false);

        self::assertSame($series, [$this->persisted[0]->getDeletedTracker(), $this->persisted[0]->getDeletedTrackerId()]);
    }

    #[TestWith([EpisodeDownloadState::downloading, 'being downloaded right now'])]
    #[TestWith([EpisodeDownloadState::cancelled, 'still being stopped'])]
    public function testARunningDownloadIsRefused(EpisodeDownloadState $state, string $message): void
    {
        $download = $this->storedDownload(7, '3', $state);
        $download->getLastAttempt()->setWorker('host:1');
        $this->holdDownloadLock($download->getId());

        $this->assertRefused($download, $message);
    }

    public function testAFileOfAnotherDownloadIsNotDeleted(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::completed);
        $other = $this->storedDownload(8, '3', EpisodeDownloadState::completed);

        $this->assertRefused($download, '#' . $other->getId(), $other);
        // Its record alone can go
        $this->deleter($download, $other)->delete($download, false);
        self::assertSame([$download], $this->removed);
    }

    public function testASymbolicLinkIsNotDeleted(): void
    {
        symlink($this->libraryDir . self::SEASON . '/' . self::FILE, $this->libraryDir . self::SEASON . '/Show_Ep_09_SUB_ITA.mp4');

        $this->assertRefused($this->storedDownload(7, '9', EpisodeDownloadState::completed), 'symbolic link');
    }

    public function testNoFileIsDeletedWhileTheLibraryCannotBeRead(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::completed);
        new Filesystem()->remove($this->libraryDir . '/0000-temp');

        $this->assertRefused($download, 'temp folder');
        $this->deleter($download)->delete($download, false);
        self::assertSame([$download], $this->removed);
    }

    private function assertRefused(EpisodeDownload $download, string $message, EpisodeDownload ...$others): void
    {
        $names = $this->names();
        try {
            $this->deleter($download, ...$others)->delete($download, true);
            self::fail('It must be refused');
        } catch (DownloadActionException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertSame([], $this->removed);
        self::assertSame($names, $this->names());
    }

    /**
     * @return list<string> what is in the season folder
     */
    private function names(): array
    {
        return array_values(array_diff(scandir($this->libraryDir . self::SEASON), ['.', '..']));
    }

    private function deleter(EpisodeDownload ...$downloads): DownloadDeleter
    {
        $this->persisted = [];
        $this->removed = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });
        $em->method('remove')->willReturnCallback(function (object $entity): void {
            $this->removed[] = $entity;
        });
        $repository = $this->createStub(EpisodeDownloadRepository::class);
        $repository->method('findByFolderAndFile')->willReturnCallback(static fn($library, string $folder, string $file): array => array_values(array_filter(
            $downloads,
            static fn(EpisodeDownload $d): bool => $d->getFolder() === $folder && $d->getFile() === $file,
        )));
        $releases = $this->createStub(EpisodeReleaseRepository::class);
        $releases->method('findOneBy')->willReturnCallback(fn(): ?EpisodeRelease => $this->release);
        $manager = new EpisodeDownloadManager(
            entityManager: $em,
            bus: $this->bus,
            providerLocator: new AnimeProviderLocator(new ServiceLocator([])),
            folderResolver: new AnimeFolderResolver($this->createStub(SeasonFolderRepository::class), '/0000-temp'),
            trackerLocator: new AnimeTrackerLocator(new ServiceLocator([])),
            episodeCalculator: new EpisodeNumberCalculator(),
            releaseRepository: $releases,
            downloadRepository: $repository,
            animeStorage: $this->storage,
            guard: $this->guard,
            retryPolicy: new DownloadRetryPolicy(),
            settings: $this->createStub(AnimeSettings::class),
            automaticFilter: $this->createStub(AutomaticDownloadFilter::class),
            logger: new NullLogger(),
        );
        $roots = new LibraryRoots($this->libraryDir);

        return new DownloadDeleter($em, $repository, $releases, $manager, new LibraryScanner($roots, '/0000-temp'), new LibraryFiles($roots), $this->guard, new NullLogger());
    }
}
