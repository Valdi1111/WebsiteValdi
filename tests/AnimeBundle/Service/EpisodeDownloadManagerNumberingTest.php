<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Model\EpisodeDownloadRequest;
use App\AnimeBundle\Model\ScrapedEpisode;
use App\AnimeBundle\Model\TrackerIdentifier;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\EpisodeReleaseRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\AnimeFolderResolver;
use App\AnimeBundle\Service\AnimeLibraryGuard;
use App\AnimeBundle\Service\AnimeProviderLocator;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\AnimeStorage;
use App\AnimeBundle\Service\AnimeTrackerLocator;
use App\AnimeBundle\Service\AutomaticDownloadFilter;
use App\AnimeBundle\Service\DownloadRetryPolicy;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\Provider\AnimeProviderInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Downloads created from a provider page get the season folder and the offset numbering.
 */
class EpisodeDownloadManagerNumberingTest extends TestCase
{
    public function testCreatedDownloadUsesTheSeasonOffset(): void
    {
        [$manager, $provider] = $this->createManager(
            scraped: [
                $this->scraped('3', 'KusuriyaNoHitorigoto3_Ep_03_SUB_ITA.mp4'),
                $this->scraped('7-8', 'KusuriyaNoHitorigoto3_Ep_07-08_SUB_ITA.mp4'),
            ],
            seasonFolder: new SeasonFolder()->setId(61987)->setTracker('myanimelist')->setFolder('/Kusuriya/Stagione 3')->setEpisodeOffset(12),
        );

        $downloads = array_map(fn($result) => $result->getDownload(), $manager->processDownloadRequest($this->request(), $provider));

        self::assertCount(2, $downloads);

        self::assertSame('/Kusuriya/Stagione 3', $downloads[0]->getFolder());
        self::assertSame('3', $downloads[0]->getOriginalEpisode());
        self::assertSame('15', $downloads[0]->getEpisode());
        self::assertSame([15], $downloads[0]->getEpisodes());
        self::assertSame('KusuriyaNoHitorigoto3_Ep_03_SUB_ITA.mp4', $downloads[0]->getOriginalFile());
        self::assertSame('KusuriyaNoHitorigoto3_Ep_15_SUB_ITA.mp4', $downloads[0]->getFile());

        self::assertSame('19-20', $downloads[1]->getEpisode());
        self::assertSame([19, 20], $downloads[1]->getEpisodes());
        self::assertSame('KusuriyaNoHitorigoto3_Ep_19-20_SUB_ITA.mp4', $downloads[1]->getFile());
    }

    public function testWithoutSeasonFolderTheProviderNameIsKept(): void
    {
        [$manager, $provider] = $this->createManager(
            scraped: [$this->scraped('07', 'Show_Ep_07_SUB_ITA.mp4')],
            seasonFolder: null,
        );

        $downloads = array_map(fn($result) => $result->getDownload(), $manager->processDownloadRequest($this->request(), $provider));

        self::assertSame('/0000-temp', $downloads[0]->getFolder());
        self::assertSame(Library::series, $downloads[0]->getLibrary());
        self::assertSame('7', $downloads[0]->getEpisode());
        self::assertSame('Show_Ep_07_SUB_ITA.mp4', $downloads[0]->getFile());
    }

    public function testAFilmOfTheFilmsLibraryIsDownloadedStraightIntoItsFolder(): void
    {
        [$manager, $provider] = $this->createManager(
            scraped: [$this->scraped('1', 'SuzumeNoTojimari_Movie_SUB_ITA.mp4')],
            seasonFolder: new SeasonFolder()->setId(61987)->setTracker('myanimelist')->setLibrary(Library::films)->setFolder('/Suzume no Tojimari (2022)')->setEpisodeOffset(0),
        );

        $download = $manager->processDownloadRequest($this->request(), $provider)[0]->getDownload();

        self::assertSame([Library::films, '/Suzume no Tojimari (2022)', 'SuzumeNoTojimari_Movie_SUB_ITA.mp4'], [$download->getLibrary(), $download->getFolder(), $download->getFile()]);
    }

    public function testThePartsOfAFilmInPartsGetTheirPartNames(): void
    {
        [$manager, $provider] = $this->createManager(
            scraped: [
                $this->scraped('1', 'Kaguya_Ep_01_SUB_ITA.mp4'),
                $this->scraped('2', 'Kaguya_Ep_02_SUB_ITA.mp4'),
            ],
            seasonFolder: new SeasonFolder()->setId(61987)->setTracker('myanimelist')->setLibrary(Library::films)->setFolder('/Kaguya (2022)')->setParts(true),
        );

        $downloads = array_map(fn($result) => $result->getDownload(), $manager->processDownloadRequest($this->request(), $provider));

        self::assertSame(['Kaguya_SUB_ITA_part1.mp4', 'Kaguya_SUB_ITA_part2.mp4'], array_map(fn($d) => $d->getFile(), $downloads));
        self::assertSame(['1', '2'], array_map(fn($d) => $d->getEpisode(), $downloads));
    }

    public function testAnEarlierPartArrivingAfterALaterOneKeepsItsProviderName(): void
    {
        [$manager, $provider] = $this->createManager(
            scraped: [
                $this->scraped('2', 'Kaguya_Ep_02_SUB_ITA.mp4'),
                $this->scraped('1', 'Kaguya_Ep_01_SUB_ITA.mp4'),
            ],
            seasonFolder: new SeasonFolder()->setId(61987)->setTracker('myanimelist')->setLibrary(Library::films)->setFolder('/Kaguya (2022)')->setParts(true),
        );

        $results = $manager->processDownloadRequest($this->request(), $provider);

        // Never refused as a collision with the later part: the preview of the season folder renumbers them
        self::assertSame(['created', 'created'], array_map(fn($result) => $result->getOutcome()->value, $results));
        self::assertSame(['Kaguya_SUB_ITA_part1.mp4', 'Kaguya_Ep_01_SUB_ITA.mp4'], array_map(fn($result) => $result->getDownload()->getFile(), $results));
    }

    public function testAFilmWhosePartsAreNotNumbersKeepsTheProviderNames(): void
    {
        [$manager, $provider] = $this->createManager(
            scraped: [
                $this->scraped('1', 'Kaguya_Ep_01_SUB_ITA.mp4'),
                $this->scraped('Special', 'Kaguya_Special_SUB_ITA.mp4'),
            ],
            seasonFolder: new SeasonFolder()->setId(61987)->setTracker('myanimelist')->setLibrary(Library::films)->setFolder('/Kaguya (2022)')->setParts(true),
        );

        $files = array_map(fn($result) => $result->getDownload()->getFile(), $manager->processDownloadRequest($this->request(), $provider));

        // The first part was alone when it arrived; with the second one the film cannot be numbered any more
        self::assertSame(['Kaguya_SUB_ITA_part1.mp4', 'Kaguya_Special_SUB_ITA.mp4'], $files);
    }

    /**
     * @param list<ScrapedEpisode> $scraped
     * @return array{0: EpisodeDownloadManager, 1: AnimeProviderInterface}
     */
    private function createManager(array $scraped, ?SeasonFolder $seasonFolder): array
    {
        $provider = $this->createStub(AnimeProviderInterface::class);
        $provider->method('scrapeEpisodes')->willReturn($scraped);

        $seasonRepository = $this->createStub(SeasonFolderRepository::class);
        $seasonRepository->method('findFresh')->willReturn($seasonFolder);

        $manager = new EpisodeDownloadManager(
            entityManager: $this->createStub(EntityManagerInterface::class),
            bus: $this->createStub(MessageBusInterface::class),
            providerLocator: new AnimeProviderLocator(new ServiceLocator([])),
            folderResolver: new AnimeFolderResolver($seasonRepository, '/0000-temp'),
            trackerLocator: new AnimeTrackerLocator(new ServiceLocator([])),
            episodeCalculator: new EpisodeNumberCalculator(),
            releaseRepository: $this->createStub(EpisodeReleaseRepository::class),
            downloadRepository: $this->createStub(EpisodeDownloadRepository::class),
            animeStorage: new AnimeStorage(new LibraryRoots(sys_get_temp_dir())),
            guard: new AnimeLibraryGuard(new LockFactory(new InMemoryStore())),
            retryPolicy: new DownloadRetryPolicy(),
            settings: $this->createStub(AnimeSettings::class),
            cache: new ArrayAdapter(),
            automaticFilter: $this->createStub(AutomaticDownloadFilter::class),
            logger: new NullLogger(),
        );

        return [$manager, $provider];
    }

    private function scraped(string $number, string $file): ScrapedEpisode
    {
        return new ScrapedEpisode()
            ->setProvider('animeworld')
            ->setEpisodeUrl('/play/kusuriya-no-hitorigoto-3.abc/' . $number)
            ->setEpisodeNumber($number)
            ->setDownloadUrl('https://cdn.example/' . $file)
            ->setFilename($file)
            ->addTracker(TrackerIdentifier::fromMyAnimeList(61987));
    }

    private function request(): EpisodeDownloadRequest
    {
        // filter=false uses the first scraped tracker as trigger; save=false keeps Doctrine and Messenger out
        return new EpisodeDownloadRequest()
            ->setUrl('https://www.animeworld.ac/play/kusuriya-no-hitorigoto-3.abc/xyz')
            ->setFilter(false)
            ->setSave(false);
    }
}
