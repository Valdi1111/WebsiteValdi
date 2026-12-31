<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Entity\SeasonFolderOperation;
use App\AnimeBundle\Exception\AnimeLibraryRecoveryNeededException;
use App\AnimeBundle\Exception\ReorganizationConflictException;
use App\AnimeBundle\Exception\ReorganizationFailedException;
use App\AnimeBundle\Exception\ReorganizationFileException;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Reorganization\PlexmatchPlan;
use App\AnimeBundle\Model\Reorganization\ReorganizationAction;
use App\AnimeBundle\Model\Reorganization\ReorganizationIssue;
use App\AnimeBundle\Model\Reorganization\ReorganizationKind;
use App\AnimeBundle\Model\Reorganization\ReorganizationPlan;
use App\AnimeBundle\Model\Reorganization\ReorganizationRequest;
use App\AnimeBundle\Model\Reorganization\SeasonFolderOperationState;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\EpisodeReleaseRepository;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SeasonFolderOperationRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\AnimeFolderResolver;
use App\AnimeBundle\Service\AnimeLibraryGuard;
use App\AnimeBundle\Service\AnimeProviderLocator;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\AnimeTrackerLocator;
use App\AnimeBundle\Service\AutomaticDownloadFilter;
use App\AnimeBundle\Service\DownloadRetryPolicy;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\Library\LibraryScanner;
use App\AnimeBundle\Service\Reorganization\FolderEpisodeNumbers;
use App\AnimeBundle\Service\Reorganization\LibraryFiles;
use App\AnimeBundle\Service\Reorganization\SeasonFolderRecovery;
use App\AnimeBundle\Service\Reorganization\SeasonFolderReorganizer;
use App\AnimeBundle\Service\Reorganization\SeasonFolderUnownedFiles;
use App\Tests\AnimeBundle\AnimeDownloadTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * Season folder creation, edit and deletion on a real temporary library: preview, conflicts, moves, journal and
 * recovery after a failure or a crash.
 */
class SeasonFolderReorganizerTest extends AnimeDownloadTestCase
{
    private const int MAL_ID = 61987;
    private const string TEMP = '/0000-temp';
    private const string SEASON = '/Kusuriya/Stagione 3';
    private const string SEASON_2 = '/Kusuriya/Stagione 2';
    private const string FILM = '/Suzume no Tojimari (2022)';

    /** @var list<EpisodeDownload> downloads of the series */
    private array $series = [];
    /** @var list<EpisodeDownload> downloads of other series */
    private array $others = [];
    private ?SeasonFolder $association = null;
    /** @var list<SeasonFolder> season folders of other anime */
    private array $otherAssociations = [];
    private ?SeasonFolderOperation $pending = null;
    /** @var list<object> */
    private array $removed = [];
    /** null, 'rollback' (the transaction fails and the database rolls back) or 'committed' (it commits, then reports an error) */
    private ?string $failTransaction = null;
    /** Number of link() calls after which LibraryFiles fails (null = never) */
    private ?int $failAfterLinks = null;
    private bool $failSync = false;
    /** Called before every folder the operation creates (e.g. to create it "by hand" first) */
    private ?\Closure $beforeCreateFolder = null;
    /** What LibraryRoots::sameFilesystem() answers (null: the real answer) */
    private ?bool $sameFilesystem = null;
    /** Whether the films library is configured */
    private bool $filmsEnabled = true;
    /** Episodes of the anime in the cached list (0: unknown) */
    private int $listTotal = 0;
    /** Names of the files that the web server cannot write */
    private array $readOnly = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->series = [];
        $this->others = [];
        $this->association = null;
        $this->otherAssociations = [];
        $this->pending = null;
        $this->removed = [];
        $this->failTransaction = null;
        $this->failAfterLinks = null;
        $this->failSync = false;
        $this->beforeCreateFolder = null;
        $this->sameFilesystem = null;
        $this->filmsEnabled = true;
        $this->listTotal = 0;
        $this->readOnly = [];
        $this->filmDir = dirname($this->libraryDir) . '/films';
        new Filesystem()->mkdir([$this->libraryDir . self::TEMP, $this->libraryDir . self::SEASON, $this->libraryDir . '/Other', $this->filmDir]);
    }

    public function testAFilmMovesFromTheTempFolderToItsFolderInTheFilmsLibrary(): void
    {
        $this->series = [$this->episode('1', 'SuzumeNoTojimari_Movie_SUB_ITA.mp4', self::TEMP)];

        // A film has no offset and no .plexmatch, whatever the request says
        $plan = $this->filmPreview(ReorganizationKind::create, self::FILM, 5, 'Suzume no Tojimari');

        self::assertFalse($plan->hasErrors(), implode(' ', $plan->errorMessages()));
        self::assertNull($plan->getPlexmatch());
        self::assertSame([self::FILM], $plan->getFoldersToCreate());
        $row = $plan->getRows()[0];
        self::assertSame(ReorganizationAction::move, $row->getAction());
        self::assertSame(Library::films, $row->getTargetLibrary());
        self::assertSame('SuzumeNoTojimari_Movie_SUB_ITA.mp4', $row->getTargetFile());
        self::assertSame('1', $row->getTargetEpisode());
        self::assertSame(['series', 'films'], [$row->toArray()['current_library'], $row->toArray()['target_library']]);

        $this->execute($plan);

        self::assertSame('video', $this->readFilm(self::FILM, 'SuzumeNoTojimari_Movie_SUB_ITA.mp4'));
        self::assertNull($this->readFile(self::TEMP, 'SuzumeNoTojimari_Movie_SUB_ITA.mp4'));
        self::assertFalse(is_file($this->filmDir . self::FILM . '/.plexmatch'));
        self::assertSame(Library::films, $this->series[0]->getLibrary());
        self::assertSame(self::FILM, $this->series[0]->getFolder());
        $association = $this->persistedOf(SeasonFolder::class)[0];
        self::assertSame([Library::films, self::FILM, 0], [$association->getLibrary(), $association->getFolder(), $association->getEpisodeOffset()]);
        $operation = $this->persistedOf(SeasonFolderOperation::class)[0];
        self::assertSame(Library::films, $operation->getLibrary());
        self::assertSame('series', $operation->getMoves()[0]['source_library']);
        self::assertSame(['library' => 'films', 'folder' => self::FILM, 'offset' => 0, 'parts' => false], $operation->getAfter());
    }

    public function testTheFilesOfAFilmInPartsAreNumberedByTheirPosition(): void
    {
        // Provider episodes 2 and 3 of the page: parts 1 and 2 (the removed episode 1 does not count)
        $removed = $this->episode('1', 'Kaguya_Ep_01_SUB_ITA.mp4', self::TEMP, onDisk: false)->setRemovedAt(new \DateTime());
        $this->series = [
            $removed,
            $this->episode('3', 'Kaguya_Ep_03_SUB_ITA.mp4', self::TEMP),
            $this->episode('2', 'Kaguya_Ep_02_SUB_ITA.mp4', self::TEMP),
        ];

        $plan = $this->filmPreview(ReorganizationKind::create, self::FILM, parts: true);

        self::assertFalse($plan->hasErrors(), implode(' ', $plan->errorMessages()));
        self::assertSame([null, 'Kaguya_SUB_ITA_part2.mp4', 'Kaguya_SUB_ITA_part1.mp4'], array_map(
            static fn($row) => $row->getDownload()->getRemovedAt() === null ? $row->getTargetFile() : null, $plan->getRows()));
        self::assertSame([ReorganizationIssue::FOLDER_CREATED], $this->warningCodes($plan), 'no parts warning');

        $this->execute($plan);

        self::assertSame('video', $this->readFilm(self::FILM, 'Kaguya_SUB_ITA_part1.mp4'));
        self::assertSame('Kaguya_SUB_ITA_part2.mp4', $this->series[1]->getFile());
        self::assertSame('3', $this->series[1]->getEpisode(), 'the episode stays the provider\'s');
        self::assertTrue($this->persistedOf(SeasonFolder::class)[0]->isParts());
    }

    public function testAFilmWithSeveralDownloadsIsAskedToBeInParts(): void
    {
        $this->series = [
            $this->episode('1', 'Kaguya_Ep_01_SUB_ITA.mp4', self::TEMP),
            $this->episode('2', 'Kaguya_Ep_02_SUB_ITA.mp4', self::TEMP),
        ];

        self::assertSame([ReorganizationIssue::FOLDER_CREATED, ReorganizationIssue::PARTS_SUGGESTED], $this->warningCodes($this->filmPreview(ReorganizationKind::create, self::FILM)));

        // Names that differ by more than the part are said; episodes that are not numbers block
        $this->series[] = $this->episode('3', 'Kaguya_Ep_03_FHD_SUB_ITA.mp4', self::TEMP);
        self::assertContains(ReorganizationIssue::PARTS_DIFFER, $this->warningCodes($this->filmPreview(ReorganizationKind::create, self::FILM, parts: true)));
        $this->series[] = $this->episode('Special', 'Kaguya_Special_SUB_ITA.mp4', self::TEMP);
        self::assertContains(ReorganizationIssue::PART_NUMBER, $this->errorCodes($this->filmPreview(ReorganizationKind::create, self::FILM, parts: true)));

        // In the series library there are no parts
        self::assertFalse(new ReorganizationRequest(ReorganizationKind::create, 'myanimelist', 1, '/X', 0, null, false, Library::series, true)->isParts());
    }

    public function testTheSameFolderInTheOtherLibraryIsAnotherPlace(): void
    {
        // A file with the target name in the series library is no conflict for the films library
        $this->writeFile(self::FILM, 'Film_Movie_SUB_ITA.mp4', 'series one');
        $this->series = [$this->episode('1', 'Film_Movie_SUB_ITA.mp4', self::TEMP)];

        $plan = $this->filmPreview(ReorganizationKind::create, self::FILM);

        self::assertSame([], $this->errorCodes($plan));
        self::assertSame([self::FILM], $plan->getFoldersToCreate(), 'the folder exists only in the series library');
    }

    public function testTheFolderOfTheFilmsLibraryIsNeverCreated(): void
    {
        new Filesystem()->remove($this->filmDir);
        $this->series = [$this->episode('1', 'Film_Movie_SUB_ITA.mp4', self::TEMP)];

        $plan = $this->filmPreview(ReorganizationKind::create, self::FILM);

        self::assertSame([ReorganizationIssue::LIBRARY_UNREACHABLE], array_map(fn($i) => $i->getCode(), $plan->getErrors()));
        self::assertStringContainsString('films library folder', $plan->errorMessages()[0]);
        self::assertSame([], $plan->getFoldersToCreate());
        self::assertDirectoryDoesNotExist($this->filmDir);
    }

    public function testAFilmsSeasonFolderWithoutFilmsLibraryCanOnlyBeDeletedKeepingTheFiles(): void
    {
        // ANIME_FILM_FOLDER emptied while a season folder and its downloads are in the films library
        $this->filmsEnabled = false;
        $this->series = [$this->episode('1', 'Film_Movie_SUB_ITA.mp4', self::TEMP, onDisk: false)->setLibrary(Library::films)->setFolder(self::FILM)];
        $this->association = new SeasonFolder()->setId(self::MAL_ID)->setTracker('myanimelist')->setLibrary(Library::films)->setFolder(self::FILM);

        foreach ([ReorganizationKind::delete_temp, ReorganizationKind::edit] as $kind) {
            $plan = $kind === ReorganizationKind::edit ? $this->filmPreview($kind, self::FILM) : $this->preview($kind);
            self::assertContains(ReorganizationIssue::LIBRARY_UNREACHABLE, $this->errorCodes($plan), $kind->value);
            self::assertStringContainsString('not configured', implode(' ', $plan->errorMessages()));
        }

        $plan = $this->preview(ReorganizationKind::delete_keep);
        self::assertFalse($plan->hasErrors(), implode(' ', $plan->errorMessages()));
        $this->execute($plan);
        self::assertSame([self::MAL_ID], array_map(static fn(SeasonFolder $s) => $s->getId(), array_values(array_filter($this->removed, static fn($e) => $e instanceof SeasonFolder))));
    }

    public function testTheRootOfTheFilmsLibraryIsNoFilmFolder(): void
    {
        $plan = $this->filmPreview(ReorganizationKind::create, '/');

        self::assertSame([ReorganizationIssue::FOLDER_NOT_ALLOWED], array_map(fn($i) => $i->getCode(), $plan->getErrors()));
        self::assertStringContainsString('"Title (Year)"', $plan->errorMessages()[0]);
    }

    public function testFilesNeverMoveBetweenLibrariesOnTwoDisks(): void
    {
        $this->sameFilesystem = false;
        $this->series = [$this->episode('1', 'Film_Movie_SUB_ITA.mp4', self::TEMP)];

        $plan = $this->filmPreview(ReorganizationKind::create, self::FILM);

        self::assertContains(ReorganizationIssue::CROSS_DEVICE, $this->errorCodes($plan));

        // A film without file (queued) only changes its record: the disks do not matter
        $this->series = [$this->episode('1', 'Other_Movie_SUB_ITA.mp4', self::TEMP, EpisodeDownloadState::created, onDisk: false)];
        self::assertSame([], $this->errorCodes($this->filmPreview(ReorganizationKind::create, self::FILM)));
    }

    public function testDeletingAFilmBackToTheTempFolderLeavesTheFilmsLibrary(): void
    {
        new Filesystem()->mkdir($this->filmDir . self::FILM);
        $download = $this->episode('1', 'Film_Movie_SUB_ITA.mp4', self::TEMP, onDisk: false)->setLibrary(Library::films)->setFolder(self::FILM);
        $this->writeFilm(self::FILM, 'Film_Movie_SUB_ITA.mp4');
        $this->series = [$download];
        $this->association = new SeasonFolder()->setId(self::MAL_ID)->setTracker('myanimelist')->setLibrary(Library::films)->setFolder(self::FILM)->setEpisodeOffset(0);

        $plan = $this->preview(ReorganizationKind::delete_temp);
        self::assertFalse($plan->hasErrors(), implode(' ', $plan->errorMessages()));
        self::assertSame(ReorganizationAction::move, $plan->getRows()[0]->getAction());

        $this->execute($plan);

        self::assertSame('video', $this->readFile(self::TEMP, 'Film_Movie_SUB_ITA.mp4'));
        self::assertNull($this->readFilm(self::FILM, 'Film_Movie_SUB_ITA.mp4'));
        self::assertSame([Library::series, self::TEMP], [$download->getLibrary(), $download->getFolder()]);
    }

    public function testTheRecoveryBringsAFilmBackToTheSeriesLibrary(): void
    {
        $this->series = [$this->episode('1', 'Film_Movie_SUB_ITA.mp4', self::TEMP)];
        $plan = $this->filmPreview(ReorganizationKind::create, self::FILM);
        $this->failTransaction = 'rollback';
        try {
            $this->execute($plan);
            self::fail('The transaction should fail');
        } catch (ReorganizationFailedException) {
        }
        $operation = $this->persistedOf(SeasonFolderOperation::class)[0];
        self::assertSame('video', $this->readFilm(self::FILM, 'Film_Movie_SUB_ITA.mp4'));

        $this->pending = $operation;
        [$recovered, $problems] = $this->reorganizer()->recoverPending(wait: true);

        self::assertSame([], $problems);
        self::assertSame(SeasonFolderOperationState::rolled_back, $recovered->getState());
        self::assertSame('video', $this->readFile(self::TEMP, 'Film_Movie_SUB_ITA.mp4'));
        self::assertDirectoryDoesNotExist($this->filmDir . self::FILM, 'the folder it created in the films library is removed');
    }

    public function testTheRecoveryWaitsForTheTwoLibrariesOnOneDisk(): void
    {
        $operation = new SeasonFolderOperation(ReorganizationKind::create, 'myanimelist', self::MAL_ID, 'tok')
            ->setLibrary(Library::films)
            ->setMoves([['download_id' => 1, 'source_library' => 'series', 'source_folder' => self::TEMP, 'source_name' => 'A.mp4',
                'temp_folder' => self::FILM, 'temp_name' => '.reorg-tok-0', 'target_folder' => self::FILM, 'target_name' => 'A.mp4', 'dev' => 1, 'ino' => 1, 'size' => 1]]);
        $this->sameFilesystem = false;

        $problems = $this->recovery()->recover($operation);

        self::assertCount(1, $problems);
        self::assertStringContainsString('not on the same disk', $problems[0]);
        self::assertSame(SeasonFolderOperationState::prepared, $operation->getState());
    }

    public function testAJournalWithoutLibrariesIsTheSeriesLibrary(): void
    {
        self::assertSame(Library::series, SeasonFolderOperation::sourceLibraryOf(['source_folder' => self::TEMP]));
        self::assertSame(Library::films, SeasonFolderOperation::sourceLibraryOf(['source_library' => 'films']));
        self::assertSame(Library::series, new SeasonFolderOperation(ReorganizationKind::create, 'myanimelist', 1, 't')->getLibrary());
    }

    public function testCreateMovesAndRenumbersTheSeries(): void
    {
        $this->series = [
            $this->episode('3', 'KusuriyaNoHitorigoto3_Ep_03_SUB_ITA.mp4', self::TEMP),
            $this->episode('4', 'KusuriyaNoHitorigoto3_Ep_04_SUB_ITA.mp4', self::TEMP),
        ];
        $this->writeFile(self::TEMP, 'KusuriyaNoHitorigoto3_Ep_04_SUB_ITA.mp4.part', 'half');

        $plan = $this->preview(ReorganizationKind::create, self::SEASON, 12);

        self::assertFalse($plan->hasErrors(), implode(' ', $plan->errorMessages()));
        self::assertSame([ReorganizationAction::move_rename, ReorganizationAction::move_rename], array_map(fn($r) => $r->getAction(), $plan->getRows()));
        self::assertSame('KusuriyaNoHitorigoto3_Ep_15_SUB_ITA.mp4', $plan->getRows()[0]->getTargetFile());

        $this->execute($plan);

        self::assertSame('video', $this->readFile(self::SEASON, 'KusuriyaNoHitorigoto3_Ep_15_SUB_ITA.mp4'));
        self::assertSame('video', $this->readFile(self::SEASON, 'KusuriyaNoHitorigoto3_Ep_16_SUB_ITA.mp4'));
        self::assertSame('half', $this->readFile(self::SEASON, 'KusuriyaNoHitorigoto3_Ep_16_SUB_ITA.mp4.part'), 'partial files travel with their download');
        self::assertNull($this->readFile(self::TEMP, 'KusuriyaNoHitorigoto3_Ep_03_SUB_ITA.mp4'));
        self::assertSame([], $this->temporaryNames(self::SEASON));

        self::assertSame(self::SEASON, $this->series[0]->getFolder());
        self::assertSame('KusuriyaNoHitorigoto3_Ep_15_SUB_ITA.mp4', $this->series[0]->getFile());
        self::assertSame('15', $this->series[0]->getEpisode());
        self::assertSame([15], $this->series[0]->getEpisodes());

        $association = $this->persistedOf(SeasonFolder::class)[0];
        self::assertSame(self::SEASON, $association->getFolder());
        self::assertSame(12, $association->getEpisodeOffset());
        self::assertSame(SeasonFolderOperationState::done, $this->persistedOf(SeasonFolderOperation::class)[0]->getState());
    }

    public function testMovesAreWrittenToDiskBeforeTheRecords(): void
    {
        $this->series = [$this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP)];
        $plan = $this->preview(ReorganizationKind::create, self::SEASON, 0);

        $this->execute($plan);
        self::assertSame(1, $this->syncCounter['syncs']);

        // A failing fsync undoes the moves like any file error
        $this->series = [$this->episode('4', 'Show_Ep_04_SUB_ITA.mp4', self::TEMP)];
        $this->persisted = [];
        $this->failSync = true;
        $this->expectException(ReorganizationFailedException::class);
        try {
            $this->execute($this->preview(ReorganizationKind::create, '/Other', 0));
        } finally {
            self::assertSame('video', $this->readFile(self::TEMP, 'Show_Ep_04_SUB_ITA.mp4'));
            self::assertNull($this->readFile('/Other', 'Show_Ep_04_SUB_ITA.mp4'));
        }
    }

    public function testChainsInTheSameFolderAreNotConflicts(): void
    {
        // Offset +12 -> +13: Ep_15 becomes Ep_16 while Ep_16 becomes Ep_17
        $this->association = $this->association(12);
        $this->series = [
            $this->episode('3', 'KusuriyaNoHitorigoto3_Ep_15_SUB_ITA.mp4', self::SEASON, original: 'KusuriyaNoHitorigoto3_Ep_03_SUB_ITA.mp4', content: 'three'),
            $this->episode('4', 'KusuriyaNoHitorigoto3_Ep_16_SUB_ITA.mp4', self::SEASON, original: 'KusuriyaNoHitorigoto3_Ep_04_SUB_ITA.mp4', content: 'four'),
        ];

        $plan = $this->preview(ReorganizationKind::edit, self::SEASON, 13);
        self::assertFalse($plan->hasErrors(), implode(' ', $plan->errorMessages()));
        $this->execute($plan);

        self::assertSame('three', $this->readFile(self::SEASON, 'KusuriyaNoHitorigoto3_Ep_16_SUB_ITA.mp4'));
        self::assertSame('four', $this->readFile(self::SEASON, 'KusuriyaNoHitorigoto3_Ep_17_SUB_ITA.mp4'));
        self::assertNull($this->readFile(self::SEASON, 'KusuriyaNoHitorigoto3_Ep_15_SUB_ITA.mp4'));
        self::assertSame(13, $this->association->getEpisodeOffset());
    }

    public function testFileAlreadyAtTheTargetBlocksEverything(): void
    {
        $this->series = [
            $this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP),
            $this->episode('4', 'Show_Ep_04_SUB_ITA.mp4', self::TEMP),
        ];
        $this->writeFile(self::SEASON, 'Show_Ep_04_SUB_ITA.mp4', 'someone else');

        $plan = $this->preview(ReorganizationKind::create, self::SEASON, 0);

        self::assertSame([ReorganizationIssue::TARGET_EXISTS], $this->errorCodes($plan));
        $this->expectException(ReorganizationConflictException::class);
        try {
            $this->execute($plan);
        } finally {
            // Nothing moved, nothing recorded
            self::assertSame('video', $this->readFile(self::TEMP, 'Show_Ep_03_SUB_ITA.mp4'));
            self::assertSame('someone else', $this->readFile(self::SEASON, 'Show_Ep_04_SUB_ITA.mp4'));
            self::assertSame([], $this->persistedOf(SeasonFolderOperation::class));
        }
    }

    public function testPartialFileOfAnotherDownloadAtTheTargetIsAConflict(): void
    {
        $this->series = [$this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP)];
        $this->writeFile(self::SEASON, 'Show_Ep_03_SUB_ITA.mp4.part', 'other half');

        self::assertSame([ReorganizationIssue::FOREIGN_PARTIAL], $this->errorCodes($this->preview(ReorganizationKind::create, self::SEASON, 0)));
    }

    public function testTargetNameOfAnotherRecordIsAConflict(): void
    {
        $this->series = [$this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP, state: EpisodeDownloadState::created, onDisk: false)];
        $this->others = [$this->storedDownload(1, '3', EpisodeDownloadState::created, folder: self::SEASON, file: 'Show_Ep_03_SUB_ITA.mp4')];

        self::assertSame([ReorganizationIssue::TARGET_OWNED], $this->errorCodes($this->preview(ReorganizationKind::create, self::SEASON, 0)));
    }

    public function testEpisodesOfAnotherAnimeInTheFolderAreAnOverlapWarning(): void
    {
        // Part 1 (another anime) has episodes 1-12 in the folder; part 2 numbered from 1 with offset 10 clashes on 11-12
        $this->others = [
            $this->storedDownload(1001, '11', EpisodeDownloadState::completed, folder: self::SEASON, file: 'Part1_Ep_11_SUB_ITA.mp4'),
            $this->storedDownload(1001, '12', EpisodeDownloadState::completed, folder: self::SEASON, file: 'Part1_Ep_12_SUB_ITA.mp4'),
        ];
        $this->series = [
            $this->episode('1', 'Part2_Ep_01_SUB_ITA.mp4', self::TEMP),
            $this->episode('2', 'Part2_Ep_02_SUB_ITA.mp4', self::TEMP),
            $this->episode('3', 'Part2_Ep_03_SUB_ITA.mp4', self::TEMP),
        ];

        $plan = $this->preview(ReorganizationKind::create, self::SEASON, 10);

        self::assertFalse($plan->hasErrors(), 'an overlap is a warning: it never blocks');
        $overlaps = array_values(array_filter($plan->getWarnings(), static fn($i) => $i->getCode() === ReorganizationIssue::EPISODE_OVERLAP));
        self::assertCount(1, $overlaps);
        self::assertSame('Episodes 11, 12 are already used in /Kusuriya/Stagione 3 by myanimelist #1001: Plex would show two episodes with the same number. Check the offset.', $overlaps[0]->getMessage());
        self::assertSame([ReorganizationIssue::EPISODE_OVERLAP], array_map(fn($i) => $i->getCode(), $plan->getRows()[0]->getWarnings()));
        self::assertStringContainsString('download #' . $this->others[0]->getId() . ' of myanimelist #1001', $plan->getRows()[0]->getWarnings()[0]->getMessage());
        self::assertSame([], $plan->getRows()[2]->getWarnings(), 'episode 13 is free');

        // The offset that continues after part 1 clashes with nothing
        self::assertNotContains(ReorganizationIssue::EPISODE_OVERLAP, $this->warningCodes($this->preview(ReorganizationKind::create, self::SEASON, 12)));
    }

    public function testFilesWithoutRecordAndRemovedRecordsTakeTheirNumbers(): void
    {
        // A file put there by hand, and a record whose file was removed on purpose (Plex still knows the episode)
        $this->writeFile(self::SEASON, 'ByHand_Ep_05_SUB_ITA.mp4');
        $this->writeFile(self::SEASON, 'ByHand_Ep_06_SUB_ITA.mp4');
        $this->writeFile(self::SEASON, 'ByHand_Ep_06_SUB_ITA.mp4.part', 'being downloaded: not counted');
        $this->writeFile(self::SEASON, 'notes.txt', 'not a video');
        $this->others = [$this->storedDownload(1001, '7', EpisodeDownloadState::completed, folder: self::SEASON, file: 'Gone_Ep_07_SUB_ITA.mp4')->setRemovedAt(new \DateTime())];
        $this->series = [
            $this->episode('5', 'Mine_Ep_05_SUB_ITA.mp4', self::TEMP),
            $this->episode('6', 'Mine_Ep_06_SUB_ITA.mp4', self::TEMP),
            $this->episode('7', 'Mine_Ep_07_SUB_ITA.mp4', self::TEMP),
        ];

        $messages = array_map(fn($i) => $i->getMessage(), array_filter($this->preview(ReorganizationKind::create, self::SEASON, 0)->getWarnings(), static fn($i) => $i->getCode() === ReorganizationIssue::EPISODE_OVERLAP));

        self::assertSame([
            'Episode 7 is already used in /Kusuriya/Stagione 3 by myanimelist #1001: Plex would show two episodes with the same number. Check the offset.',
            'Episode 5 is already used in /Kusuriya/Stagione 3 by files without record: Plex would show two episodes with the same number. Check the offset.',
        ], array_values($messages));
    }

    public function testAFileNameInAnotherEncodingDoesNotBreakThePreview(): void
    {
        // A Latin-1 name, put there by hand: the preview messages are JSON
        $this->writeFile(self::SEASON, "Pok\xE9mon_Ep_01.mp4");
        $this->series = [$this->episode('1', 'Show_Ep_01_SUB_ITA.mp4', self::TEMP)];

        $plan = $this->preview(ReorganizationKind::create, self::SEASON, 0);

        self::assertContains(ReorganizationIssue::EPISODE_OVERLAP, $this->warningCodes($plan));
        self::assertStringContainsString('Pok?mon_Ep_01.mp4', $plan->getRows()[0]->getWarnings()[0]->getMessage());
        self::assertNotSame('', $plan->getFingerprint());
        self::assertJson(json_encode($plan->toArray(), JSON_THROW_ON_ERROR));
    }

    public function testAnotherAssociationOnTheFolderIsNamed(): void
    {
        $this->otherAssociations = [new SeasonFolder()->setId(1001)->setTracker('myanimelist')->setFolder(self::SEASON)->setEpisodeOffset(0)];
        $this->series = [$this->episode('1', 'Part2_Ep_01_SUB_ITA.mp4', self::TEMP)];

        $shared = array_values(array_filter($this->preview(ReorganizationKind::create, self::SEASON, 12)->getWarnings(), static fn($i) => $i->getCode() === ReorganizationIssue::SHARED_FOLDER));

        self::assertSame(['The folder is also used by myanimelist #1001 (offset 0).'], array_map(fn($i) => $i->getMessage(), $shared));
    }

    public function testTheAnimesOwnEpisodesNeverOverlap(): void
    {
        // Applying the same folder again: the anime's own records and files are already there
        $this->association = $this->association(0);
        $this->series = [
            $this->episode('1', 'Show_Ep_01_SUB_ITA.mp4', self::SEASON),
            $this->episode('2', 'Show_Ep_02_SUB_ITA.mp4', self::SEASON),
        ];

        self::assertNotContains(ReorganizationIssue::EPISODE_OVERLAP, $this->warningCodes($this->preview(ReorganizationKind::edit, self::SEASON, 0)));
    }

    public function testTwoDownloadsOnOneNameAreConflicts(): void
    {
        // Two records on the same file, and two episodes ending on the same name
        $this->series = [
            $this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP),
            $this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP, onDisk: false),
        ];

        $codes = $this->errorCodes($this->preview(ReorganizationKind::create, self::SEASON, 0));

        self::assertContains(ReorganizationIssue::DUPLICATE_SOURCE, $codes);
        self::assertContains(ReorganizationIssue::DUPLICATE_TARGET, $codes);
    }

    public function testRunningDownloadBlocks(): void
    {
        $running = $this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP, state: EpisodeDownloadState::downloading);
        $running->getLastAttempt()->setWorker('host:1');
        $this->series = [$running];
        $this->holdDownloadLock($running->getId());

        self::assertSame([ReorganizationIssue::RUNNING], $this->errorCodes($this->preview(ReorganizationKind::create, self::SEASON, 0)));
    }

    public function testNegativeEpisodeBlocks(): void
    {
        $this->series = [$this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP)];

        self::assertSame([ReorganizationIssue::NEGATIVE_EPISODE], $this->errorCodes($this->preview(ReorganizationKind::create, self::SEASON, -5)));
    }

    public function testFolderIsNotTheRootNorTheTemp(): void
    {
        self::assertSame([ReorganizationIssue::FOLDER_NOT_ALLOWED], $this->errorCodes($this->preview(ReorganizationKind::create, '/', 0)));
        self::assertSame([ReorganizationIssue::FOLDER_NOT_ALLOWED], $this->errorCodes($this->preview(ReorganizationKind::create, self::TEMP . '/sub', 0)));
        self::assertSame([ReorganizationIssue::ASSOCIATION_EXISTS], $this->errorCodes((function () {
            $this->association = $this->association(0);
            return $this->preview(ReorganizationKind::create, self::SEASON, 0);
        })()));
    }

    public function testAMissingFolderIsCreatedWithItsSeriesFolder(): void
    {
        $this->series = [$this->episode('3', 'NewShow_Ep_03_SUB_ITA.mp4', self::TEMP)];

        $plan = $this->preview(ReorganizationKind::create, '/NewShow/Stagione 1', 0, 'New Show');

        self::assertSame([], $this->errorCodes($plan));
        self::assertSame(['/NewShow', '/NewShow/Stagione 1'], $plan->getFoldersToCreate());
        self::assertContains(ReorganizationIssue::SERIES_FOLDER_CREATED, $this->warningCodes($plan));
        self::assertContains(ReorganizationIssue::FOLDER_CREATED, $this->warningCodes($plan));

        $this->execute($plan);

        foreach (['/NewShow', '/NewShow/Stagione 1'] as $folder) {
            clearstatcache();
            self::assertSame(02775, fileperms($this->libraryDir . $folder) & 07777, "$folder has the Flysystem mode");
        }
        self::assertSame('video', $this->readFile('/NewShow/Stagione 1', 'NewShow_Ep_03_SUB_ITA.mp4'));
        self::assertSame("Title: New Show\n", $this->readFile('/NewShow', '.plexmatch'));
        $operation = $this->persistedOf(SeasonFolderOperation::class)[0];
        self::assertSame(['/NewShow', '/NewShow/Stagione 1'], $operation->getCreatedFolders());
        self::assertSame(['folder' => '/NewShow', 'content' => "Title: New Show\n"], $operation->getCreatedPlexmatch());
    }

    public function testANewSeasonFolderInAnExistingSeriesIsNotANewSeries(): void
    {
        $plan = $this->preview(ReorganizationKind::create, '/Kusuriya/Stagione 4', 0);

        self::assertSame(['/Kusuriya/Stagione 4'], $plan->getFoldersToCreate());
        self::assertNotContains(ReorganizationIssue::SERIES_FOLDER_CREATED, $this->warningCodes($plan));
    }

    public function testASeriesWithoutDownloadsOnlyGetsItsFolders(): void
    {
        $this->execute($this->preview(ReorganizationKind::create, '/NewShow/Stagione 1', 0));

        self::assertDirectoryExists($this->libraryDir . '/NewShow/Stagione 1');
        self::assertSame(SeasonFolderOperationState::done, $this->persistedOf(SeasonFolderOperation::class)[0]->getState());
    }

    public function testFolderNamesThatAreNotCreated(): void
    {
        $this->writeFile('', 'AFile', 'not a folder');

        foreach (['/.hidden/Stagione 1', '/Show /Stagione 1', '/Show./Stagione 1', "/Sho\tw/Stagione 1", '/AFile/Stagione 1'] as $folder) {
            $plan = $this->preview(ReorganizationKind::create, $folder, 0);
            self::assertSame([ReorganizationIssue::FOLDER_NOT_ALLOWED], $this->errorCodes($plan), $folder);
            self::assertSame([], $plan->getFoldersToCreate(), $folder);
        }
    }

    public function testAnUnmountedLibraryCreatesNothing(): void
    {
        // An unmounted disk leaves an empty mount point
        new Filesystem()->remove([$this->libraryDir . self::TEMP, $this->libraryDir . '/Kusuriya', $this->libraryDir . '/Other']);

        $plan = $this->preview(ReorganizationKind::create, '/NewShow/Stagione 1', 0);

        self::assertSame([ReorganizationIssue::LIBRARY_UNREACHABLE], $this->errorCodes($plan));
        self::assertSame([], $plan->getFoldersToCreate());
    }

    public function testNoFolderIsCreatedThroughALinkLeadingOutside(): void
    {
        $outside = $this->libraryDir . '/../outside';
        new Filesystem()->mkdir($outside);
        symlink($outside, $this->libraryDir . '/Linked');

        $plan = $this->preview(ReorganizationKind::create, '/Linked/Stagione 1', 0);

        self::assertSame([ReorganizationIssue::FOLDER_NOT_ALLOWED], $this->errorCodes($plan));
        self::assertSame([], $plan->getFoldersToCreate());
    }

    public function testALinkInsideTheLibraryIsAccepted(): void
    {
        symlink($this->libraryDir . '/Kusuriya', $this->libraryDir . '/KusuriyaLink');

        $plan = $this->preview(ReorganizationKind::create, '/KusuriyaLink/Stagione 9', 0);

        self::assertSame([], $this->errorCodes($plan));
        self::assertSame(['/KusuriyaLink/Stagione 9'], $plan->getFoldersToCreate());
    }

    public function testAFolderThatDiffersOnlyByCaseIsWarned(): void
    {
        $plan = $this->preview(ReorganizationKind::create, '/other/Stagione 1', 0);

        self::assertContains(ReorganizationIssue::FOLDER_CASE, $this->warningCodes($plan));
    }

    public function testAFolderCreatedByHandAfterThePreviewIsRefused(): void
    {
        $plan = $this->preview(ReorganizationKind::create, '/NewShow/Stagione 1', 0);
        mkdir($this->libraryDir . '/NewShow');

        $this->expectException(ReorganizationConflictException::class);
        $this->execute($plan);
    }

    public function testAFileErrorRemovesTheCreatedFolders(): void
    {
        $this->series = [
            $this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP, content: 'three'),
            $this->episode('4', 'Show_Ep_04_SUB_ITA.mp4', self::TEMP, content: 'four'),
        ];
        $plan = $this->preview(ReorganizationKind::create, '/NewShow/Stagione 1', 0);
        $this->failAfterLinks = 2;

        try {
            $this->execute($plan);
            self::fail('The move should fail');
        } catch (ReorganizationFailedException $e) {
            self::assertStringContainsString('was undone', $e->getMessage());
        }

        self::assertSame('three', $this->readFile(self::TEMP, 'Show_Ep_03_SUB_ITA.mp4'));
        self::assertDirectoryDoesNotExist($this->libraryDir . '/NewShow');
        self::assertSame(SeasonFolderOperationState::rolled_back, $this->persistedOf(SeasonFolderOperation::class)[0]->getState());
    }

    public function testUndoingAPreparedOperationRemovesItsFoldersAndItsPlexmatch(): void
    {
        $this->series = [$this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP)];
        $plan = $this->preview(ReorganizationKind::create, '/NewShow/Stagione 1', 0, 'New Show');
        $this->failTransaction = 'rollback';

        try {
            $this->execute($plan);
            self::fail('The transaction should fail');
        } catch (ReorganizationFailedException) {
        }
        self::assertSame("Title: New Show\n", $this->readFile('/NewShow', '.plexmatch'), 'written before the records');

        $this->pending = $this->persistedOf(SeasonFolderOperation::class)[0];
        [$recovered, $problems] = $this->reorganizer()->recoverPending(wait: true);

        self::assertSame([], $problems);
        self::assertSame(SeasonFolderOperationState::rolled_back, $recovered->getState());
        self::assertSame('video', $this->readFile(self::TEMP, 'Show_Ep_03_SUB_ITA.mp4'));
        self::assertDirectoryDoesNotExist($this->libraryDir . '/NewShow');
    }

    public function testAnUndoneFolderThatIsNotEmptyIsLeftWithAWarning(): void
    {
        $plan = $this->preview(ReorganizationKind::create, '/NewShow/Stagione 1', 0, 'New Show');
        $this->failTransaction = 'rollback';
        try {
            $this->execute($plan);
        } catch (ReorganizationFailedException) {
        }
        // Someone put a file there, and changed the .plexmatch, before the recovery
        $this->writeFile('/NewShow/Stagione 1', 'extra.txt', 'mine');
        $this->writeFile('/NewShow', '.plexmatch', "Title: Mine\n");

        $this->pending = $this->persistedOf(SeasonFolderOperation::class)[0];
        [$recovered, $problems] = $this->reorganizer()->recoverPending(wait: true);

        self::assertSame([], $problems, 'what is left is a warning, never a problem');
        self::assertSame(SeasonFolderOperationState::rolled_back, $recovered->getState());
        self::assertSame('mine', $this->readFile('/NewShow/Stagione 1', 'extra.txt'));
        self::assertSame("Title: Mine\n", $this->readFile('/NewShow', '.plexmatch'));
        self::assertStringContainsString('was left', (string) $recovered->getError());
    }

    public function testCompletingAnOperationKeepsItsFolders(): void
    {
        $this->series = [$this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP)];
        $plan = $this->preview(ReorganizationKind::create, '/NewShow/Stagione 1', 0);
        $this->failTransaction = 'committed';
        try {
            $this->execute($plan);
        } catch (ReorganizationFailedException) {
        }

        $this->pending = $this->persistedOf(SeasonFolderOperation::class)[0];
        [$recovered, $problems] = $this->reorganizer()->recoverPending(wait: true);

        self::assertSame([], $problems);
        self::assertSame(SeasonFolderOperationState::done, $recovered->getState());
        self::assertSame('video', $this->readFile('/NewShow/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4'));
    }

    public function testAFolderMadeByHandDuringTheOperationIsNeverRemoved(): void
    {
        $this->series = [$this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP)];
        $plan = $this->preview(ReorganizationKind::create, '/NewShow/Stagione 1', 0);
        // The file manager (outside the guard) creates the series folder between the plan and its mkdir()
        $this->beforeCreateFolder = function (string $folder): void {
            if ($folder === '/NewShow') {
                mkdir($this->libraryDir . '/NewShow');
            }
        };

        try {
            $this->execute($plan);
            self::fail('The folder creation should fail');
        } catch (ReorganizationFailedException $e) {
            self::assertStringContainsString('was undone', $e->getMessage());
        }

        self::assertDirectoryExists($this->libraryDir . '/NewShow', 'not created by the operation: never removed');
        self::assertSame('video', $this->readFile(self::TEMP, 'Show_Ep_03_SUB_ITA.mp4'));
    }

    public function testACrashBeforeTheFoldersAreCreatedRemovesNothingOfTheUser(): void
    {
        // Journal written, then the process died before any mkdir(); the user then made the folder by hand
        $operation = new SeasonFolderOperation(ReorganizationKind::create, 'myanimelist', self::MAL_ID, 'x');
        $operation->setCreatedFolders(['/NewShow', '/NewShow/Stagione 1']);
        mkdir($this->libraryDir . '/NewShow');

        self::assertSame([], $this->recovery()->recover($operation));
        self::assertDirectoryExists($this->libraryDir . '/NewShow');
        self::assertSame(SeasonFolderOperationState::rolled_back, $operation->getState());
    }

    public function testACrashBetweenTwoFoldersRemovesTheOneCreated(): void
    {
        // The first mkdir() was done and recorded, the second not
        $operation = new SeasonFolderOperation(ReorganizationKind::create, 'myanimelist', self::MAL_ID, 'x');
        $operation->setCreatedFolders(['/NewShow', '/NewShow/Stagione 1']);
        $files = new LibraryFiles($this->roots());
        $files->createFolder(Library::series, '/NewShow');
        $operation->markFolderCreated('/NewShow', $files->folderInode(Library::series, '/NewShow'));

        self::assertSame([], $this->recovery()->recover($operation));
        self::assertDirectoryDoesNotExist($this->libraryDir . '/NewShow');
    }

    public function testCompletingAnOperationCreatesItsMissingFoldersAgain(): void
    {
        // db_saved with the file still at its source, and the new folders gone (removed by hand)
        $files = new LibraryFiles($this->roots());
        $this->writeFile(self::TEMP, 'Show_Ep_03_SUB_ITA.mp4', 'three');
        $stat = $files->stat(Library::series, self::TEMP, 'Show_Ep_03_SUB_ITA.mp4');
        $operation = new SeasonFolderOperation(ReorganizationKind::create, 'myanimelist', self::MAL_ID, 'x');
        $operation->setCreatedFolders(['/NewShow', '/NewShow/Stagione 1'])->setMoves([[
            'download_id' => 3, 'source_folder' => self::TEMP, 'source_name' => 'Show_Ep_03_SUB_ITA.mp4',
            'temp_folder' => '/NewShow/Stagione 1', 'temp_name' => '.reorg-x-0', 'target_folder' => '/NewShow/Stagione 1', 'target_name' => 'Show_Ep_03_SUB_ITA.mp4',
            'dev' => $stat['dev'], 'ino' => $stat['ino'], 'size' => $stat['size'],
        ]])->setState(SeasonFolderOperationState::db_saved);

        self::assertSame([], $this->recovery()->recover($operation));
        self::assertSame(SeasonFolderOperationState::done, $operation->getState());
        self::assertSame('three', $this->readFile('/NewShow/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4'));
    }

    public function testTheRecoveryWaitsForAnUnmountedLibrary(): void
    {
        $operation = new SeasonFolderOperation(ReorganizationKind::create, 'myanimelist', self::MAL_ID, 'x');
        $operation->setCreatedFolders(['/NewShow', '/NewShow/Stagione 1'])->setState(SeasonFolderOperationState::db_saved);
        new Filesystem()->remove([$this->libraryDir . self::TEMP, $this->libraryDir . '/Kusuriya', $this->libraryDir . '/Other']);

        $problems = $this->recovery()->recover($operation);

        self::assertCount(1, $problems);
        self::assertStringContainsString('did nothing', $problems[0]);
        self::assertSame(SeasonFolderOperationState::db_saved, $operation->getState(), 'still pending');
        self::assertDirectoryDoesNotExist($this->libraryDir . '/NewShow', 'nothing created inside the mount point');
    }

    public function testAnEditCanTargetANewFolder(): void
    {
        $this->association = $this->association(0);
        $this->series = [$this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::SEASON)];

        $this->execute($this->preview(ReorganizationKind::edit, '/Kusuriya/Stagione 4', 0));

        self::assertSame('video', $this->readFile('/Kusuriya/Stagione 4', 'Show_Ep_03_SUB_ITA.mp4'));
        self::assertSame('/Kusuriya/Stagione 4', $this->series[0]->getFolder());
    }

    public function testAPlexmatchWrittenInAnExistingSeriesFolderIsKeptByTheUndo(): void
    {
        $plan = $this->preview(ReorganizationKind::create, '/Kusuriya/Stagione 4', 0, 'Kusuriya');
        $this->failTransaction = 'rollback';
        try {
            $this->execute($plan);
        } catch (ReorganizationFailedException) {
        }

        $this->pending = $this->persistedOf(SeasonFolderOperation::class)[0];
        [$recovered] = $this->reorganizer()->recoverPending(wait: true);

        self::assertSame(SeasonFolderOperationState::rolled_back, $recovered->getState());
        self::assertDirectoryDoesNotExist($this->libraryDir . '/Kusuriya/Stagione 4');
        self::assertSame("Title: Kusuriya\n", $this->readFile('/Kusuriya', '.plexmatch'), 'only a .plexmatch in a new series folder is removed');
    }

    public function testADeletionToTheTempFolderNeedsIt(): void
    {
        $this->association = $this->association(0);
        rmdir($this->libraryDir . self::TEMP);

        self::assertSame([ReorganizationIssue::FOLDER_MISSING], $this->errorCodes($this->preview(ReorganizationKind::delete_temp)));
    }

    public function testQueuedDownloadOnlyChangesItsRecord(): void
    {
        $queued = $this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP, state: EpisodeDownloadState::created, onDisk: false);
        $waiting = $this->episode('4', null, self::TEMP, state: EpisodeDownloadState::error_starting, onDisk: false);
        $this->series = [$queued, $waiting];

        $plan = $this->preview(ReorganizationKind::create, self::SEASON, 1);

        self::assertSame([ReorganizationAction::db_only, ReorganizationAction::db_only], array_map(fn($r) => $r->getAction(), $plan->getRows()));
        $this->execute($plan);
        self::assertSame('Show_Ep_04_SUB_ITA.mp4', $queued->getFile());
        self::assertSame(self::SEASON, $waiting->getFolder());
        self::assertNull($waiting->getFile());
        self::assertSame('5', $waiting->getEpisode());
    }

    public function testDeleteToTempRestoresTheProviderNames(): void
    {
        $this->association = $this->association(12);
        $this->series = [$this->episode('3', 'KusuriyaNoHitorigoto3_Ep_15_SUB_ITA.mp4', self::SEASON, original: 'KusuriyaNoHitorigoto3_Ep_03_SUB_ITA.mp4')];

        $this->execute($this->preview(ReorganizationKind::delete_temp));

        self::assertSame('video', $this->readFile(self::TEMP, 'KusuriyaNoHitorigoto3_Ep_03_SUB_ITA.mp4'));
        self::assertSame(self::TEMP, $this->series[0]->getFolder());
        self::assertSame('3', $this->series[0]->getEpisode());
        self::assertSame([$this->association], $this->removed);
    }

    public function testDeleteToTempSaysWhichFilesWithoutRecordStay(): void
    {
        $this->association = $this->association(0);
        $this->series = [$this->episode('3', 'Show_Ep_03.mp4', self::SEASON)];
        $messages = fn(ReorganizationKind $kind): array => array_values(array_map(
            static fn($issue) => $issue->getMessage(),
            array_filter($this->preview($kind)->getWarnings(), static fn($issue) => $issue->getCode() === ReorganizationIssue::UNOWNED_FILES_LEFT),
        ));
        self::assertSame([], $messages(ReorganizationKind::delete_temp));

        $this->writeFile(self::SEASON, 'Show_Ep_01.mp4', 'one');
        self::assertSame(['1 video file without a record stays in /Kusuriya/Stagione 3: only the files of the downloads go back to the temp folder.'], $messages(ReorganizationKind::delete_temp));
        $this->writeFile(self::SEASON, 'Trailer.mp4');
        self::assertSame(['2 video files without a record stay in /Kusuriya/Stagione 3: only the files of the downloads go back to the temp folder.'], $messages(ReorganizationKind::delete_temp));
        self::assertSame([], $messages(ReorganizationKind::delete_keep), 'every file stays, there is nothing to say');

        $this->execute($this->preview(ReorganizationKind::delete_temp));
        self::assertSame('one', $this->readFile(self::SEASON, 'Show_Ep_01.mp4'));
        self::assertSame('video', $this->readFile(self::TEMP, 'Show_Ep_03.mp4'));
    }

    public function testDeleteKeepingTheFilesMovesNothing(): void
    {
        $this->association = $this->association(12);
        $this->series = [$this->episode('3', 'KusuriyaNoHitorigoto3_Ep_15_SUB_ITA.mp4', self::SEASON, original: 'KusuriyaNoHitorigoto3_Ep_03_SUB_ITA.mp4')];

        $plan = $this->preview(ReorganizationKind::delete_keep);
        self::assertSame([ReorganizationAction::none], array_map(fn($r) => $r->getAction(), $plan->getRows()));
        $this->execute($plan);

        self::assertSame('video', $this->readFile(self::SEASON, 'KusuriyaNoHitorigoto3_Ep_15_SUB_ITA.mp4'));
        self::assertSame([$this->association], $this->removed);
    }

    public function testEditWarnsAboutDownloadsThatDoNotMatchTheCurrentOffset(): void
    {
        // The offset was set after the downloads (the Kusuriya case on dev)
        $this->association = $this->association(12);
        $this->series = [$this->episode('3', 'KusuriyaNoHitorigoto3_Ep_03_SUB_ITA.mp4', self::SEASON)];

        $plan = $this->preview(ReorganizationKind::edit, self::SEASON, 12);

        self::assertSame([ReorganizationIssue::MISALIGNED], array_map(fn($i) => $i->getCode(), $plan->getWarnings()));
        self::assertSame(ReorganizationAction::rename, $plan->getRows()[0]->getAction());
    }

    public function testAnEditTakesTheEpisodesAddedByHandAlong(): void
    {
        $this->association = $this->association(0);
        $this->listTotal = 12;
        $this->series = [$this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::SEASON), $this->episode('4', 'Show_Ep_04_SUB_ITA.mp4', self::SEASON)];
        $this->writeFile(self::SEASON, 'By hand - Episode 1.mkv', 'one');
        $this->writeFile(self::SEASON, 'Show_Ep_02_SUB_ITA.mp4', 'two');
        $this->writeFile(self::SEASON, 'notes.txt', 'not a video');

        $plan = $this->editPreview('/Kusuriya/Stagione 1', 24);

        self::assertFalse($plan->hasErrors());
        self::assertSame([
            'By hand - Episode 1.mkv' => '/Kusuriya/Stagione 1/By hand - Episode 25.mkv',
            'Show_Ep_02_SUB_ITA.mp4' => '/Kusuriya/Stagione 1/Show_Ep_26_SUB_ITA.mp4',
        ], self::unowned($plan));
        self::assertSame([2, 4, 2], [$plan->summary()['downloads'], $plan->summary()['files'], $plan->summary()['unowned_files']]);

        $this->execute($plan);

        self::assertSame('one', $this->readFile('/Kusuriya/Stagione 1', 'By hand - Episode 25.mkv'));
        self::assertSame('two', $this->readFile('/Kusuriya/Stagione 1', 'Show_Ep_26_SUB_ITA.mp4'));
        self::assertSame('video', $this->readFile('/Kusuriya/Stagione 1', 'Show_Ep_27_SUB_ITA.mp4'));
        self::assertNull($this->readFile(self::SEASON, 'Show_Ep_02_SUB_ITA.mp4'));
        self::assertSame('not a video', $this->readFile(self::SEASON, 'notes.txt'));
        self::assertSame([$this->series[0]->getId(), $this->series[1]->getId(), null, null], array_column($this->persistedOf(SeasonFolderOperation::class)[0]->getMoves(), 'download_id'));
        self::assertSame([], $this->persistedOf(EpisodeDownload::class), 'no record is made for them');
    }

    public function testTheFilesOfTheOtherPartsOfTheFolderStay(): void
    {
        // Part 2 (13-24) of a folder that part 1 has by hand, without a season folder, and part 3 from 25 on
        $this->association = $this->association(12);
        $this->listTotal = 12;
        $this->otherAssociations = [new SeasonFolder()->setId(1003)->setTracker('myanimelist')->setFolder(self::SEASON)->setEpisodeOffset(24)];
        $this->series = [$this->episode('2', 'Show_Ep_14.mp4', self::SEASON, original: 'Show_Ep_02.mp4')->setEpisode('14')->setEpisodes([14])];
        foreach (['Show_Ep_12.mp4', 'Show_Ep_13.mp4', 'Show_Ep_24.mp4', 'Show_Ep_25.mp4', 'Trailer.mp4'] as $name) {
            $this->writeFile(self::SEASON, $name);
        }

        self::assertSame([
            'Show_Ep_12.mp4' => null,
            'Show_Ep_13.mp4' => '/Kusuriya/Stagione 2/Show_Ep_01.mp4',
            'Show_Ep_24.mp4' => '/Kusuriya/Stagione 2/Show_Ep_12.mp4',
            'Show_Ep_25.mp4' => null,
            'Trailer.mp4' => null,
        ], self::unowned($this->editPreview('/Kusuriya/Stagione 2', 0)));

        // Another anime from the same offset: without downloads, nothing says whose the files are
        $this->otherAssociations[] = new SeasonFolder()->setId(1002)->setTracker('myanimelist')->setFolder(self::SEASON)->setEpisodeOffset(12);
        [$downloads, $this->series] = [$this->series, []];
        self::assertSame([], array_filter(self::unowned($this->editPreview('/Kusuriya/Stagione 2', 0))));
        $this->series = $downloads;

        // A longer total does not reach into part 3
        $this->listTotal = 24;
        self::assertNull(self::unowned($this->editPreview('/Kusuriya/Stagione 2', 0))['Show_Ep_25.mp4']);
    }

    public function testTheUserChoosesTheFilesWithoutRecord(): void
    {
        $this->association = $this->association(0);
        $this->series = [$this->episode('2', 'Show_Ep_02.mp4', self::SEASON)];
        $this->writeFile(self::SEASON, 'Show_Ep_01.mp4', 'one');
        $this->writeFile(self::SEASON, 'Trailer.mp4', 'trailer');

        self::assertSame(['Show_Ep_01.mp4' => null, 'Trailer.mp4' => null], self::unowned($this->editPreview('/Kusuriya/Stagione 2', 12, [])));

        // Without a number the name is kept; a name that is not there chooses nothing
        $plan = $this->editPreview('/Kusuriya/Stagione 2', 12, ['Trailer.mp4', 'Gone.mp4']);
        self::assertSame(['Show_Ep_01.mp4' => null, 'Trailer.mp4' => '/Kusuriya/Stagione 2/Trailer.mp4'], self::unowned($plan));
        self::assertSame([ReorganizationIssue::MISSING_MARKER], array_column($plan->toArray()['unowned_files'][1]['warnings'], 'code'));

        $this->execute($plan);
        self::assertSame('one', $this->readFile(self::SEASON, 'Show_Ep_01.mp4'));
        self::assertSame('trailer', $this->readFile('/Kusuriya/Stagione 2', 'Trailer.mp4'));
    }

    public function testAFileWithoutRecordThatCannotMoveStaysUnlessTheUserAskedForIt(): void
    {
        $this->association = $this->association(0);
        $this->listTotal = 12;
        // Episode 5 was never downloaded: its record gets the name of the file added by hand
        $this->series = [$this->episode('5', 'Show_Ep_05.mp4', self::TEMP, EpisodeDownloadState::error_downloading, onDisk: false)];
        $this->others = [$this->storedDownload(1001, '4', EpisodeDownloadState::completed, folder: self::SEASON_2, file: 'Show_Ep_04.mp4')];
        $this->readOnly = ['Show_Ep_01.mp4'];
        foreach (['Show_Ep_01.mp4', 'Show_Ep_2.mp4', 'Show_Ep_02.mp4', 'Show_Ep_03.mp4', 'Show_Ep_04.mp4', 'Show_Ep_05.mp4', 'Show_Ep_06.mp4'] as $name) {
            $this->writeFile(self::SEASON, $name);
        }
        $this->writeFile(self::SEASON_2, 'Show_Ep_03.mp4');
        $issues = static fn(ReorganizationPlan $plan, string $key): array => array_filter(array_map(
            static fn(array $file): array => array_column($file[$key], 'code'),
            array_column($plan->toArray()['unowned_files'], null, 'source_name'),
        ));

        $plan = $this->editPreview(self::SEASON_2, 0);

        self::assertFalse($plan->hasErrors(), 'the operation is the same as without these files');
        self::assertSame(['Show_Ep_02.mp4', 'Show_Ep_06.mp4', 'Show_Ep_2.mp4'], array_keys(array_filter(self::unowned($plan))));
        $expected = [
            'Show_Ep_01.mp4' => [ReorganizationIssue::NOT_WRITABLE],
            'Show_Ep_03.mp4' => [ReorganizationIssue::TARGET_EXISTS],
            'Show_Ep_04.mp4' => [ReorganizationIssue::TARGET_OWNED],
            'Show_Ep_05.mp4' => [ReorganizationIssue::DUPLICATE_TARGET],
        ];
        self::assertSame($expected, array_intersect_key($issues($plan, 'warnings'), $expected));

        $asked = $this->editPreview(self::SEASON_2, 0, array_keys($expected));
        self::assertTrue($asked->hasErrors());
        self::assertSame($expected, $issues($asked, 'errors'));
        self::assertStringContainsString('Show_Ep_03.mp4: /Kusuriya/Stagione 2/Show_Ep_03.mp4 already exists on disk.', implode("\n", $asked->errorMessages()));

        // Renumbered, "Ep_2" and "Ep_02" get one name
        self::assertSame([ReorganizationIssue::DUPLICATE_TARGET], $issues($this->editPreview(self::SEASON_2, 10), 'warnings')['Show_Ep_2.mp4']);
    }

    public function testFilesWithoutRecordAreRenumberedInTheSameFolder(): void
    {
        // A chain through the two kinds of files: 1 -> 2 -> 3 -> 4
        $this->association = $this->association(0);
        $this->listTotal = 12;
        $this->series = [$this->episode('2', 'Show_Ep_02.mp4', self::SEASON, content: 'two')];
        $this->writeFile(self::SEASON, 'Show_Ep_01.mp4', 'one');
        $this->writeFile(self::SEASON, 'Show_Ep_03.mp4', 'three');
        $this->writeFile(self::SEASON, 'Trailer.mp4');
        $this->readOnly = ['Trailer.mp4'];

        $plan = $this->editPreview(self::SEASON, 1);

        self::assertFalse($plan->hasErrors());
        self::assertNotContains(ReorganizationIssue::EPISODE_OVERLAP, $this->warningCodes($plan), 'the numbers are left by the files that had them');
        self::assertSame(['Show_Ep_01.mp4' => self::SEASON . '/Show_Ep_02.mp4', 'Show_Ep_03.mp4' => self::SEASON . '/Show_Ep_04.mp4'], self::unowned($plan), 'the trailer has nothing to change');

        $this->execute($plan);
        self::assertSame(['one', 'two', 'three'], array_map(fn(int $n) => $this->readFile(self::SEASON, "Show_Ep_0$n.mp4"), [2, 3, 4]));

        // Left where it is, episode 3 keeps the name that episode 2 needs: as before, the user has to decide
        $this->setUp();
        $this->association = $this->association(0);
        $this->series = [$this->episode('2', 'Show_Ep_02.mp4', self::SEASON)];
        $this->writeFile(self::SEASON, 'Show_Ep_03.mp4');
        self::assertSame([ReorganizationIssue::TARGET_EXISTS], $this->errorCodes($this->editPreview(self::SEASON, 1, [])));
    }

    public function testTheFileOfAMissingDownloadIsNotRenamedAgain(): void
    {
        // Renamed by hand from episode 1 to 13: the file is the one of the download, and a relink must find it
        $this->association = $this->association(0);
        $this->listTotal = 24;
        $this->series = [$this->episode('1', 'Show_Ep_01.mp4', self::SEASON, onDisk: false)];
        $this->writeFile(self::SEASON, 'Show_Ep_13.mp4');

        $plan = $this->editPreview(self::SEASON, 12);

        self::assertSame(['Show_Ep_13.mp4' => null], self::unowned($plan));
        self::assertSame([ReorganizationIssue::TARGET_EXISTS], $this->errorCodes($plan));
    }

    public function testAFileWithoutRecordClashesWithTheEpisodesOfTheNewFolder(): void
    {
        $this->association = $this->association(0);
        $this->listTotal = 12;
        $this->others = [$this->storedDownload(1001, '1', EpisodeDownloadState::completed, folder: self::SEASON_2, file: 'Other_Ep_01.mp4')->setEpisodes([1])];
        $this->writeFile(self::SEASON, 'Show_Ep_01.mp4');

        $plan = $this->editPreview(self::SEASON_2, 0);

        self::assertContains(ReorganizationIssue::EPISODE_OVERLAP, $this->warningCodes($plan));
        self::assertSame([ReorganizationIssue::EPISODE_OVERLAP], array_column($plan->toArray()['unowned_files'][0]['warnings'], 'code'));
    }

    public function testNoFileWithoutRecordIsOfferedWhenTheSeasonStaysOrIsNew(): void
    {
        $this->association = $this->association(0);
        $this->listTotal = 12;
        $this->series = [$this->episode('2', 'Show_Ep_02.mp4', self::SEASON)];
        $this->writeFile(self::SEASON, 'Show_Ep_01.mp4');
        self::assertSame([], self::unowned($this->editPreview(self::SEASON, 0)));
        self::assertSame([], self::unowned($this->preview(ReorganizationKind::delete_temp)));

        $this->association = null;
        self::assertSame([], self::unowned($this->preview(ReorganizationKind::create, self::SEASON_2, 0)));
    }

    public function testTheFilesOfAFilmFolderAreOfTheFilm(): void
    {
        $folder = '/Suzume (2022)';
        $this->association = $this->association(0)->setFolder($folder)->setLibrary(Library::films);
        $this->writeFilm($folder, 'Suzume_Movie_SUB_ITA.mp4');
        $request = new ReorganizationRequest(ReorganizationKind::edit, 'myanimelist', self::MAL_ID, '/Suzume no Tojimari (2022)', 0, library: Library::films);

        self::assertSame(['Suzume_Movie_SUB_ITA.mp4' => '/Suzume no Tojimari (2022)/Suzume_Movie_SUB_ITA.mp4'], self::unowned($this->reorganizer()->preview($request)));

        $this->otherAssociations = [new SeasonFolder()->setId(1003)->setTracker('myanimelist')->setLibrary(Library::films)->setFolder($folder)->setEpisodeOffset(0)];
        self::assertSame(['Suzume_Movie_SUB_ITA.mp4' => null], self::unowned($this->reorganizer()->preview($request)));
    }

    public function testAFileAddedByHandAfterThePreviewIsRefused(): void
    {
        $this->association = $this->association(0);
        $this->listTotal = 12;
        $this->series = [$this->episode('2', 'Show_Ep_02.mp4', self::SEASON)];
        $plan = $this->editPreview(self::SEASON_2, 0);
        $this->writeFile(self::SEASON, 'Show_Ep_01.mp4');

        $this->expectException(ReorganizationConflictException::class);
        $this->execute($plan);
    }

    public function testTheRecoveryBringsTheFilesWithoutRecordBack(): void
    {
        $this->association = $this->association(0);
        $this->listTotal = 12;
        $this->writeFile(self::SEASON, 'Show_Ep_01.mp4', 'one');
        $this->writeFile(self::SEASON, 'Show_Ep_02.mp4', 'two');
        $plan = $this->editPreview(self::SEASON_2, 12);
        $this->failTransaction = 'rollback';
        try {
            $this->execute($plan);
            self::fail('The transaction should fail');
        } catch (ReorganizationFailedException) {
        }
        self::assertSame('one', $this->readFile(self::SEASON_2, 'Show_Ep_13.mp4'));
        unlink($this->libraryDir . self::SEASON_2 . '/Show_Ep_14.mp4');

        $this->pending = $this->persistedOf(SeasonFolderOperation::class)[0];
        [$recovered, $problems] = $this->reorganizer()->recoverPending(wait: true);

        self::assertSame([], $problems);
        self::assertSame('one', $this->readFile(self::SEASON, 'Show_Ep_01.mp4'));
        self::assertStringContainsString('Show_Ep_02.mp4 (a file without record) was not found', (string) $recovered->getError());
    }

    public function testAFileNameInAnotherEncodingCannotBeChosen(): void
    {
        $this->association = $this->association(0);
        $this->listTotal = 12;
        $this->writeFile(self::SEASON, "Pok\xE9mon_Ep_01.mp4");

        $plan = $this->editPreview(self::SEASON_2, 0);

        self::assertSame(['Pok?mon_Ep_01.mp4' => null], self::unowned($plan));
        self::assertFalse($plan->toArray()['unowned_files'][0]['selectable']);
    }

    public function testChangedLibraryAfterThePreviewIsRefused(): void
    {
        $this->series = [$this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP)];
        $plan = $this->preview(ReorganizationKind::create, self::SEASON, 0);

        // A file appears where the episode would go
        $this->writeFile(self::SEASON, 'Show_Ep_03_SUB_ITA.mp4', 'new');

        try {
            $this->execute($plan);
            self::fail('The preview changed');
        } catch (ReorganizationConflictException $e) {
            self::assertStringContainsString('changed since the preview', $e->getMessage());
            self::assertTrue($e->getPlan()->hasErrors());
        }
        self::assertSame('video', $this->readFile(self::TEMP, 'Show_Ep_03_SUB_ITA.mp4'));
    }

    public function testFileErrorUndoesTheMovesAtOnce(): void
    {
        $this->series = [
            $this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP, content: 'three'),
            $this->episode('4', 'Show_Ep_04_SUB_ITA.mp4', self::TEMP, content: 'four'),
        ];
        $plan = $this->preview(ReorganizationKind::create, self::SEASON, 1);
        // Both files reach their temporary names, then the first final link fails
        $this->failAfterLinks = 2;

        try {
            $this->execute($plan);
            self::fail('The move should fail');
        } catch (ReorganizationFailedException $e) {
            self::assertStringContainsString('was undone', $e->getMessage());
        }

        self::assertSame('three', $this->readFile(self::TEMP, 'Show_Ep_03_SUB_ITA.mp4'));
        self::assertSame('four', $this->readFile(self::TEMP, 'Show_Ep_04_SUB_ITA.mp4'));
        self::assertSame([], $this->temporaryNames(self::SEASON));
        self::assertSame(self::TEMP, $this->series[0]->getFolder());
        self::assertSame(SeasonFolderOperationState::rolled_back, $this->persistedOf(SeasonFolderOperation::class)[0]->getState());
    }

    public function testDatabaseFailureLeavesTheOperationPendingAndTheRecoveryUndoesIt(): void
    {
        $this->series = [$this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP)];
        $plan = $this->preview(ReorganizationKind::create, self::SEASON, 1);
        $this->failTransaction = 'rollback';

        try {
            $this->execute($plan);
            self::fail('The transaction should fail');
        } catch (ReorganizationFailedException $e) {
            self::assertStringContainsString('run the recovery', $e->getMessage());
        }

        $operation = $this->persistedOf(SeasonFolderOperation::class)[0];
        self::assertSame(SeasonFolderOperationState::prepared, $operation->getState(), 'the state change was rolled back with the records');
        self::assertSame('video', $this->readFile(self::SEASON, 'Show_Ep_04_SUB_ITA.mp4'));

        // The library is blocked until the recovery runs
        $this->pending = $operation;
        try {
            $this->preview(ReorganizationKind::create, self::SEASON, 1);
            self::fail('The library should be blocked');
        } catch (AnimeLibraryRecoveryNeededException) {
        }

        [$recovered, $problems] = $this->reorganizer()->recoverPending(wait: true);
        self::assertSame([], $problems);
        self::assertSame(SeasonFolderOperationState::rolled_back, $recovered->getState());
        self::assertSame('video', $this->readFile(self::TEMP, 'Show_Ep_03_SUB_ITA.mp4'));
        self::assertNull($this->readFile(self::SEASON, 'Show_Ep_04_SUB_ITA.mp4'));
    }

    /**
     * A crash can leave each file at its source, at its temporary name, at its target, or at two names at once
     * (between link() and unlink()). The recovery follows the inodes.
     */
    public function testRecoveryAfterACrashInEveryPosition(): void
    {
        foreach ([SeasonFolderOperationState::prepared, SeasonFolderOperationState::db_saved] as $state) {
            new Filesystem()->remove([$this->libraryDir . self::TEMP, $this->libraryDir . self::SEASON]);
            new Filesystem()->mkdir([$this->libraryDir . self::TEMP, $this->libraryDir . self::SEASON]);
            $files = new LibraryFiles($this->roots());
            $moves = [];
            foreach (['source', 'temp', 'target', 'temp+target', 'source+temp'] as $n => $where) {
                $name = "Show_Ep_0{$n}_SUB_ITA.mp4";
                $this->writeFile(self::TEMP, $name, "file $n");
                $stat = $files->stat(Library::series, self::TEMP, $name);
                $move = [
                    'download_id' => $n, 'source_folder' => self::TEMP, 'source_name' => $name,
                    'temp_folder' => self::SEASON, 'temp_name' => ".reorg-x-$n", 'target_folder' => self::SEASON, 'target_name' => "Show_Ep_1{$n}_SUB_ITA.mp4",
                    'dev' => $stat['dev'], 'ino' => $stat['ino'], 'size' => $stat['size'],
                ];
                $moves[] = $move;
                match ($where) {
                    'source' => null,
                    'temp' => $files->move(Library::series, self::TEMP, $name, Library::series, self::SEASON, $move['temp_name']),
                    'target' => $files->move(Library::series, self::TEMP, $name, Library::series, self::SEASON, $move['target_name']),
                    'temp+target' => [$files->move(Library::series, self::TEMP, $name, Library::series, self::SEASON, $move['temp_name']), $files->link(Library::series, self::SEASON, $move['temp_name'], Library::series, self::SEASON, $move['target_name'])],
                    'source+temp' => $files->link(Library::series, self::TEMP, $name, Library::series, self::SEASON, $move['temp_name']),
                };
            }
            $operation = new SeasonFolderOperation(ReorganizationKind::create, 'myanimelist', self::MAL_ID, 'x');
            $operation->setMoves($moves)->setState($state);

            $problems = $this->recovery()->recover($operation);

            self::assertSame([], $problems, $state->value);
            foreach ($moves as $n => $move) {
                $done = $state === SeasonFolderOperationState::db_saved;
                self::assertSame("file $n", $this->readFile($done ? self::SEASON : self::TEMP, $done ? $move['target_name'] : $move['source_name']), "$state->value #$n");
                self::assertNull($this->readFile($done ? self::TEMP : self::SEASON, $done ? $move['source_name'] : $move['target_name']), "$state->value #$n");
            }
            self::assertSame([], $this->temporaryNames(self::SEASON), $state->value);
            self::assertSame($state === SeasonFolderOperationState::db_saved ? SeasonFolderOperationState::done : SeasonFolderOperationState::rolled_back, $operation->getState());
        }
    }

    public function testRecoveryNeverOverwrites(): void
    {
        $files = new LibraryFiles($this->roots());
        $this->writeFile(self::SEASON, '.reorg-x-0', 'moved');
        $stat = $files->stat(Library::series, self::SEASON, '.reorg-x-0');
        // Something else took the source name meanwhile
        $this->writeFile(self::TEMP, 'Show_Ep_01_SUB_ITA.mp4', 'intruder');
        $operation = new SeasonFolderOperation(ReorganizationKind::create, 'myanimelist', self::MAL_ID, 'x');
        $operation->setMoves([[
            'download_id' => 1, 'source_folder' => self::TEMP, 'source_name' => 'Show_Ep_01_SUB_ITA.mp4',
            'temp_folder' => self::SEASON, 'temp_name' => '.reorg-x-0', 'target_folder' => self::SEASON, 'target_name' => 'Show_Ep_02_SUB_ITA.mp4',
            'dev' => $stat['dev'], 'ino' => $stat['ino'], 'size' => $stat['size'],
        ]]);

        $problems = $this->recovery()->recover($operation);

        self::assertCount(1, $problems);
        self::assertSame('intruder', $this->readFile(self::TEMP, 'Show_Ep_01_SUB_ITA.mp4'));
        self::assertSame('moved', $this->readFile(self::SEASON, '.reorg-x-0'));
        self::assertSame(SeasonFolderOperationState::prepared, $operation->getState(), 'still pending');
    }

    public function testCommittedTransactionReportedAsFailedIsCompletedByTheRecovery(): void
    {
        $this->series = [$this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP)];
        $plan = $this->preview(ReorganizationKind::create, self::SEASON, 1);
        $this->failTransaction = 'committed';

        try {
            $this->execute($plan);
            self::fail('The transaction should report an error');
        } catch (ReorganizationFailedException) {
        }

        $operation = $this->persistedOf(SeasonFolderOperation::class)[0];
        self::assertSame(SeasonFolderOperationState::db_saved, $operation->getState());
        $this->pending = $operation;

        [$recovered, $problems] = $this->reorganizer()->recoverPending(wait: true);

        self::assertSame([], $problems);
        self::assertSame(SeasonFolderOperationState::done, $recovered->getState(), 'never undone blindly: the records say the files moved');
        self::assertSame('video', $this->readFile(self::SEASON, 'Show_Ep_04_SUB_ITA.mp4'));
    }

    public function testCompletingAChainWhoseFilesAreStillAtTheirSources(): void
    {
        // db_saved, but every file of a chain is still at its source (link/unlink not on disk before a power loss)
        $files = new LibraryFiles($this->roots());
        $moves = [];
        foreach ([1, 2, 3] as $n) {
            $this->writeFile(self::SEASON, "Show_Ep_0{$n}_SUB_ITA.mp4", "file $n");
            $stat = $files->stat(Library::series, self::SEASON, "Show_Ep_0{$n}_SUB_ITA.mp4");
            $moves[] = [
                'download_id' => $n, 'source_folder' => self::SEASON, 'source_name' => "Show_Ep_0{$n}_SUB_ITA.mp4",
                'temp_folder' => self::SEASON, 'temp_name' => ".reorg-x-$n", 'target_folder' => self::SEASON, 'target_name' => 'Show_Ep_0' . ($n + 1) . '_SUB_ITA.mp4',
                'dev' => $stat['dev'], 'ino' => $stat['ino'], 'size' => $stat['size'],
            ];
        }
        $operation = new SeasonFolderOperation(ReorganizationKind::edit, 'myanimelist', self::MAL_ID, 'x');
        $operation->setMoves($moves)->setState(SeasonFolderOperationState::db_saved);

        self::assertSame([], $this->recovery()->recover($operation), 'one run is enough');
        foreach ([1, 2, 3] as $n) {
            self::assertSame("file $n", $this->readFile(self::SEASON, 'Show_Ep_0' . ($n + 1) . '_SUB_ITA.mp4'));
        }
        self::assertNull($this->readFile(self::SEASON, 'Show_Ep_01_SUB_ITA.mp4'));
        // A second run changes nothing
        $operation->setState(SeasonFolderOperationState::db_saved);
        self::assertSame([], $this->recovery()->recover($operation));
    }

    /**
     * A file name already numbered differently from the provider (the provider offsets its names): the warning shows
     * both numbers, in the words of the drawer ("provider episode").
     */
    public function testNumberingWarningsNameTheProviderEpisodeNumber(): void
    {
        $this->series = [
            $this->episode('13', 'DrStone4_Ep_37_SUB_ITA.mp4', self::TEMP),
            $this->episode('OVA', 'DrStone4_OVA_SUB_ITA.mp4', self::TEMP),
        ];

        $plan = $this->preview(ReorganizationKind::create, self::SEASON, 24);

        self::assertSame(['The file name says episode 37, the provider says episode 13: the provider\'s number is used.'],
            array_map(fn($issue) => $issue->getMessage(), $plan->getRows()[0]->getWarnings()));
        self::assertSame(['The provider\'s episode number "OVA" is not a number: nothing is offset.'],
            array_map(fn($issue) => $issue->getMessage(), $plan->getRows()[1]->getWarnings()));
    }

    public function testFileDeletedByHandIsOnlyAWarning(): void
    {
        $files = new LibraryFiles($this->roots());
        $this->writeFile(self::TEMP, 'Show_Ep_01_SUB_ITA.mp4');
        $stat = $files->stat(Library::series, self::TEMP, 'Show_Ep_01_SUB_ITA.mp4');
        $operation = new SeasonFolderOperation(ReorganizationKind::create, 'myanimelist', self::MAL_ID, 'x');
        $operation->setMoves([[
            'download_id' => 1, 'source_folder' => self::TEMP, 'source_name' => 'Show_Ep_01_SUB_ITA.mp4',
            'temp_folder' => self::SEASON, 'temp_name' => '.reorg-x-0', 'target_folder' => self::SEASON, 'target_name' => 'Show_Ep_02_SUB_ITA.mp4',
            'dev' => $stat['dev'], 'ino' => $stat['ino'], 'size' => $stat['size'],
        ]]);
        unlink($this->libraryDir . self::TEMP . '/Show_Ep_01_SUB_ITA.mp4');

        self::assertSame([], $this->recovery()->recover($operation));
        self::assertSame(SeasonFolderOperationState::rolled_back, $operation->getState());
        self::assertStringContainsString('was not found', $operation->getError());
    }

    public function testAbandonUnblocksTheLibrary(): void
    {
        $operation = new SeasonFolderOperation(ReorganizationKind::create, 'myanimelist', self::MAL_ID, 'x');
        $this->pending = $operation;

        self::assertSame($operation, $this->reorganizer()->abandonPending('checked by hand'));

        self::assertSame(SeasonFolderOperationState::abandoned, $operation->getState());
        self::assertStringContainsString('checked by hand', $operation->getError());
        self::assertFalse($this->preview(ReorganizationKind::create, self::SEASON, 0)->hasErrors());
    }

    public function testRecordOfAnotherAnimeOnTheSameFileBlocks(): void
    {
        $this->series = [$this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP)];
        $this->others = [$this->storedDownload(1, '3', EpisodeDownloadState::completed, folder: self::TEMP, file: 'Show_Ep_03_SUB_ITA.mp4')];

        self::assertSame([ReorganizationIssue::DUPLICATE_SOURCE], $this->errorCodes($this->preview(ReorganizationKind::create, self::SEASON, 0)));
    }

    public function testRecordWithoutFolderHasNoFile(): void
    {
        // A file with the same name at the library root must never be taken for it
        $this->writeFile('/', 'Show_Ep_03_SUB_ITA.mp4', 'unrelated');
        $orphan = $this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP, onDisk: false);
        $orphan->setFolder(null);
        $this->series = [$orphan];

        $plan = $this->preview(ReorganizationKind::create, self::SEASON, 0);
        $this->execute($plan);

        self::assertSame(ReorganizationAction::db_only, $plan->getRows()[0]->getAction());
        self::assertSame('unrelated', $this->readFile('/', 'Show_Ep_03_SUB_ITA.mp4'));
    }

    public function testFragmentsBlock(): void
    {
        $this->series = [$this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP)];
        $this->writeFile(self::TEMP, 'Show_Ep_03_SUB_ITA.mp4.part-Frag12', 'fragment');

        self::assertSame([ReorganizationIssue::FRAGMENTS], $this->errorCodes($this->preview(ReorganizationKind::create, self::SEASON, 0)));
    }

    public function testEditWithoutAssociationIsAnError(): void
    {
        self::assertSame([ReorganizationIssue::ASSOCIATION_MISSING], $this->errorCodes($this->preview(ReorganizationKind::edit, self::SEASON, 0)));
    }

    public function testExecutedPlanStillShowsWhereTheFilesWere(): void
    {
        $this->series = [$this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP)];

        $executed = $this->execute($this->preview(ReorganizationKind::create, self::SEASON, 1))->toArray();

        self::assertSame(self::TEMP, $executed['rows'][0]['current_folder']);
        self::assertSame('Show_Ep_03_SUB_ITA.mp4', $executed['rows'][0]['current_file']);
        self::assertSame('Show_Ep_04_SUB_ITA.mp4', $executed['rows'][0]['target_file']);
    }

    public function testPlexmatchIsCreatedInTheSeriesFolder(): void
    {
        $this->series = [$this->episode('3', 'Show_Ep_03_SUB_ITA.mp4', self::TEMP)];

        $plan = $this->preview(ReorganizationKind::create, self::SEASON, 0, 'Kusuriya no Hitorigoto');

        self::assertSame(PlexmatchPlan::ACTION_CREATE, $plan->getPlexmatch()->getAction());
        self::assertSame('/Kusuriya/.plexmatch', $plan->getPlexmatch()->toArray()['path']);
        $this->execute($plan);
        self::assertSame("Title: Kusuriya no Hitorigoto\n", $this->readFile('/Kusuriya', '.plexmatch'));
    }

    public function testExistingPlexmatchIsNeverReplacedWithoutAsking(): void
    {
        $this->writeFile('/Kusuriya', '.plexmatch', "Title: Something else\n");

        $plan = $this->preview(ReorganizationKind::create, self::SEASON, 0, 'Kusuriya no Hitorigoto');

        self::assertSame(PlexmatchPlan::ACTION_KEEP, $plan->getPlexmatch()->getAction());
        self::assertSame("Title: Something else\n", $plan->getPlexmatch()->getExisting());
        self::assertSame([ReorganizationIssue::PLEXMATCH_DIFFERENT], array_map(fn($i) => $i->getCode(), $plan->getWarnings()));
        $this->execute($plan);
        self::assertSame("Title: Something else\n", $this->readFile('/Kusuriya', '.plexmatch'));
    }

    public function testPlexmatchIsReplacedWhenAsked(): void
    {
        $this->writeFile('/Kusuriya', '.plexmatch', "Title: Something else\n");

        $this->execute($this->preview(ReorganizationKind::create, self::SEASON, 0, 'Kusuriya no Hitorigoto', replace: true));

        self::assertSame("Title: Kusuriya no Hitorigoto\n", $this->readFile('/Kusuriya', '.plexmatch'));
        self::assertSame([], array_values(array_filter(scandir($this->libraryDir . '/Kusuriya'), fn($n) => str_starts_with($n, '.reorg-'))));
    }

    public function testSamePlexmatchIsKeptSilently(): void
    {
        $this->writeFile('/Kusuriya', '.plexmatch', "Title: Kusuriya no Hitorigoto\n");

        $plan = $this->preview(ReorganizationKind::create, self::SEASON, 0, 'Kusuriya no Hitorigoto');

        self::assertSame(PlexmatchPlan::ACTION_KEEP, $plan->getPlexmatch()->getAction());
        self::assertSame([], $plan->getWarnings());
    }

    public function testNoPlexmatchWithoutASeriesFolderOrATitle(): void
    {
        new Filesystem()->mkdir($this->libraryDir . '/Flat');
        self::assertSame(PlexmatchPlan::ACTION_UNAVAILABLE, $this->preview(ReorganizationKind::create, '/Flat', 0, 'Title')->getPlexmatch()->getAction());
        self::assertSame(PlexmatchPlan::ACTION_SKIP, $this->preview(ReorganizationKind::create, self::SEASON, 0)->getPlexmatch()->getAction());
    }

    public function testDeletionNeverTouchesThePlexmatch(): void
    {
        $this->association = $this->association(0);
        $this->writeFile('/Kusuriya', '.plexmatch', "Title: Kusuriya no Hitorigoto\n");

        $plan = $this->preview(ReorganizationKind::delete_keep);
        $this->execute($plan);

        self::assertNull($plan->getPlexmatch());
        self::assertSame("Title: Kusuriya no Hitorigoto\n", $this->readFile('/Kusuriya', '.plexmatch'));
    }

    public function testAPlexmatchWrittenAfterThePreviewChangesTheFingerprint(): void
    {
        $plan = $this->preview(ReorganizationKind::create, self::SEASON, 0, 'Kusuriya no Hitorigoto');
        $this->writeFile('/Kusuriya', '.plexmatch', "Title: Other\n");

        $this->expectException(ReorganizationConflictException::class);
        $this->execute($plan);
    }

    private function preview(ReorganizationKind $kind, ?string $folder = null, ?int $offset = null, ?string $plexmatchTitle = null, bool $replace = false): ReorganizationPlan
    {
        return $this->reorganizer()->preview(new ReorganizationRequest($kind, 'myanimelist', self::MAL_ID, $folder, $offset, $plexmatchTitle, $replace));
    }

    /**
     * @param list<string>|null $unownedFiles
     */
    private function editPreview(string $folder, int $offset, ?array $unownedFiles = null): ReorganizationPlan
    {
        return $this->reorganizer()->preview(new ReorganizationRequest(ReorganizationKind::edit, 'myanimelist', self::MAL_ID, $folder, $offset, unownedFiles: $unownedFiles));
    }

    /**
     * @return array<string, ?string> each file without record of the plan: where it goes, null when it stays
     */
    private static function unowned(ReorganizationPlan $plan): array
    {
        $files = [];
        foreach ($plan->toArray()['unowned_files'] as $file) {
            $files[$file['source_name']] = $file['selected'] ? $file['target_folder'] . '/' . $file['target_name'] : null;
        }

        return $files;
    }

    private function filmPreview(ReorganizationKind $kind, string $folder, int $offset = 0, ?string $plexmatchTitle = null, bool $parts = false): ReorganizationPlan
    {
        return $this->reorganizer()->preview(new ReorganizationRequest($kind, 'myanimelist', self::MAL_ID, $folder, $offset, $plexmatchTitle, false, Library::films, $parts));
    }

    private function readFilm(string $folder, string $file): ?string
    {
        $path = $this->filmDir . $folder . '/' . $file;

        return is_file($path) ? file_get_contents($path) : null;
    }

    private function writeFilm(string $folder, string $file, string $content = 'video'): void
    {
        new Filesystem()->dumpFile($this->filmDir . $folder . '/' . $file, $content);
    }

    private function execute(ReorganizationPlan $plan): ReorganizationPlan
    {
        return $this->reorganizer()->execute($plan->getRequest(), $plan->getFingerprint());
    }

    private function reorganizer(): SeasonFolderReorganizer
    {
        $operations = $this->createStub(SeasonFolderOperationRepository::class);
        $operations->method('findPending')->willReturnCallback(fn() => $this->pending?->getState()->isPending() ? $this->pending : null);
        $guard = new AnimeLibraryGuard(new LockFactory(new FlockStore($this->lockDir)), $operations);

        $seasons = $this->createStub(SeasonFolderRepository::class);
        $seasons->method('findFresh')->willReturnCallback(fn() => $this->association);
        $seasons->method('findBy')->willReturnCallback(fn(array $criteria) => array_values(array_filter(
            $this->otherAssociations,
            static fn(SeasonFolder $s) => !isset($criteria['folder']) || $s->getFolder() === $criteria['folder'],
        )));

        $downloads = $this->createStub(EpisodeDownloadRepository::class);
        $downloads->method('findSeriesDownloads')->willReturnCallback(fn() => $this->series);
        $downloads->method('findByFolderAndFile')->willReturnCallback(fn(Library $library, string $folder, string $file) => array_values(array_filter(
            [...$this->series, ...$this->others],
            static fn(EpisodeDownload $d) => $d->getLibrary() === $library && $d->getFolder() === $folder && $d->getFile() === $file,
        )));
        $downloads->method('findByFolder')->willReturnCallback(fn(Library $library, string $folder) => array_values(array_filter(
            [...$this->series, ...$this->others],
            static fn(EpisodeDownload $d) => $d->getLibrary() === $library && $d->getFolder() === $folder,
        )));

        $em = $this->reorganizationEntityManager();
        $manager = new EpisodeDownloadManager(
            entityManager: $em,
            bus: $this->bus,
            providerLocator: new AnimeProviderLocator(new ServiceLocator([])),
            folderResolver: new AnimeFolderResolver($seasons, self::TEMP),
            trackerLocator: new AnimeTrackerLocator(new ServiceLocator([])),
            episodeCalculator: new EpisodeNumberCalculator(),
            releaseRepository: $this->createStub(EpisodeReleaseRepository::class),
            downloadRepository: $downloads,
            animeStorage: $this->storage,
            guard: $guard,
            retryPolicy: new DownloadRetryPolicy(),
            settings: $this->createStub(AnimeSettings::class),
            automaticFilter: $this->createStub(AutomaticDownloadFilter::class),
            logger: new NullLogger(),
        );

        $lists = $this->createStub(ListAnimeRepository::class);
        $lists->method('findOneBy')->willReturnCallback(fn() => $this->listTotal > 0 ? new ListAnime()->setNumEpisodes($this->listTotal) : null);
        $scanner = new LibraryScanner($this->roots(), self::TEMP);
        $folderNumbers = new FolderEpisodeNumbers($downloads, $scanner, new EpisodeNumberCalculator());
        $files = $this->libraryFiles();

        return new SeasonFolderReorganizer(
            operationRepository: $operations,
            seasonFolderRepository: $seasons,
            downloadRepository: $downloads,
            calculator: new EpisodeNumberCalculator(),
            downloadManager: $manager,
            files: $files,
            scanner: $scanner,
            roots: $this->roots(),
            folderNumbers: $folderNumbers,
            unownedFiles: new SeasonFolderUnownedFiles($downloads, $seasons, $lists, $folderNumbers, new EpisodeNumberCalculator(), $scanner, $files),
            guard: $guard,
            recovery: $this->recovery($em),
            entityManager: $em,
            tempFolder: self::TEMP,
            auditLogger: new NullLogger(),
        );
    }

    private function recovery(?EntityManagerInterface $em = null): SeasonFolderRecovery
    {
        return new SeasonFolderRecovery(new LibraryFiles($this->roots()), new LibraryScanner($this->roots(), self::TEMP), $this->roots(), $em ?? $this->reorganizationEntityManager(), new NullLogger());
    }

    private ?\ArrayObject $syncCounter = null;

    /** The series library of the test, and its films library next to it */
    private function roots(): LibraryRoots
    {
        if (!$this->filmsEnabled) {
            return new LibraryRoots($this->libraryDir);
        }
        if ($this->sameFilesystem === null) {
            return new LibraryRoots($this->libraryDir, $this->filmDir);
        }

        return new readonly class($this->libraryDir, $this->filmDir, $this->sameFilesystem) extends LibraryRoots {
            public function __construct(string $series, ?string $films, private bool $same)
            {
                parent::__construct($series, $films);
            }

            public function sameFilesystem(): ?bool
            {
                return $this->same;
            }
        };
    }

    /**
     * Library files that fail after $failAfterLinks successful link() calls, or on fsync() with $failSync.
     */
    private function libraryFiles(): LibraryFiles
    {
        $counter = new \ArrayObject(['links' => 0, 'syncs' => 0]);
        $failAfter = $this->failAfterLinks;
        $this->syncCounter = $counter;

        return new readonly class($this->roots(), $counter, $failAfter, $this->failSync, $this->beforeCreateFolder, $this->readOnly) extends LibraryFiles {
            public function __construct(LibraryRoots $roots, private \ArrayObject $counter, private ?int $failAfter, private bool $failSync, private ?\Closure $beforeCreateFolder, private array $readOnly)
            {
                parent::__construct($roots);
            }

            public function canBeMoved(Library $library, string $folder, string $name): bool
            {
                return !in_array($name, $this->readOnly, true) && parent::canBeMoved($library, $folder, $name);
            }

            public function createFolder(Library $library, string $folder): void
            {
                if ($this->beforeCreateFolder !== null) {
                    ($this->beforeCreateFolder)($folder);
                }
                parent::createFolder($library, $folder);
            }

            public function sync(Library $library, string $folder, string $name): void
            {
                $this->counter['syncs']++;
                if ($this->failSync) {
                    throw new ReorganizationFileException('Simulated fsync failure');
                }
                parent::sync($library, $folder, $name);
            }

            public function link(Library $fromLibrary, string $fromFolder, string $fromName, Library $toLibrary, string $toFolder, string $toName): void
            {
                if ($this->failAfter !== null && $this->counter['links'] >= $this->failAfter) {
                    throw new ReorganizationFileException('Simulated failure');
                }
                $this->counter['links']++;
                parent::link($fromLibrary, $fromFolder, $fromName, $toLibrary, $toFolder, $toName);
            }
        };
    }

    /**
     * Entity manager stub: records persist/remove, gives ids on flush, runs transactions (or fails them, rolling the
     * operation state back as the database would).
     */
    private function reorganizationEntityManager(): EntityManagerInterface
    {
        $em = $this->entityManager(...$this->series);
        $em->method('remove')->willReturnCallback(function (object $entity): void {
            $this->removed[] = $entity;
        });
        $em->method('wrapInTransaction')->willReturnCallback(function (callable $operation) {
            if ($this->failTransaction === null) {
                return $operation();
            }
            $operations = $this->persistedOf(SeasonFolderOperation::class);
            $snapshot = array_map(fn(EpisodeDownload $d) => [$d, $d->getFolder(), $d->getFile(), $d->getEpisode(), $d->getEpisodes()], $this->series);
            $operation();
            if ($this->failTransaction === 'rollback') {
                // What the database would do: nothing of the transaction stays
                foreach ($snapshot as [$download, $folder, $file, $episode, $numbers]) {
                    $download->setFolder($folder)->setFile($file)->setEpisode($episode)->setEpisodes($numbers);
                }
                foreach ($operations as $journal) {
                    $journal->setState(SeasonFolderOperationState::prepared);
                }
            }
            throw new \RuntimeException('Simulated database failure');
        });

        return $em;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return list<T>
     */
    private function persistedOf(string $class): array
    {
        return array_values(array_filter($this->persisted, static fn(object $e) => $e instanceof $class));
    }

    private function episode(string $number, ?string $file, string $folder, EpisodeDownloadState $state = EpisodeDownloadState::completed, ?string $original = null, bool $onDisk = true, string $content = 'video'): EpisodeDownload
    {
        $download = $this->storedDownload(self::MAL_ID, $number, $state, folder: $folder, file: $file ?? 'unused');
        $download->setFile($file)->setOriginalFile($original ?? $file)->setEpisode($number);
        if ($onDisk && $file !== null) {
            $this->writeFile($folder, $file, $content);
        }

        return $download;
    }

    private function association(int $offset): SeasonFolder
    {
        return new SeasonFolder()->setId(self::MAL_ID)->setTracker('myanimelist')->setFolder(self::SEASON)->setEpisodeOffset($offset);
    }

    /**
     * @return list<string>
     */
    private function warningCodes(ReorganizationPlan $plan): array
    {
        return array_map(static fn($i) => $i->getCode(), $plan->getWarnings());
    }

    /**
     * @return list<string>
     */
    private function errorCodes(ReorganizationPlan $plan): array
    {
        $codes = array_map(fn($i) => $i->getCode(), $plan->getErrors());
        foreach ($plan->getRows() as $row) {
            foreach ($row->getErrors() as $issue) {
                $codes[] = $issue->getCode();
            }
        }

        return array_values(array_unique($codes));
    }

    /**
     * @return list<string>
     */
    private function temporaryNames(string $folder): array
    {
        return array_values(array_filter(scandir($this->libraryDir . $folder), static fn(string $n) => str_starts_with($n, SeasonFolderReorganizer::TEMP_PREFIX)));
    }
}
