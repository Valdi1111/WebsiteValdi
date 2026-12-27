<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\SeasonFolderOperation;
use App\AnimeBundle\Exception\LibraryFixConflictException;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\LibraryCheckReport;
use App\AnimeBundle\Model\Library\LibraryCheckSeries;
use App\AnimeBundle\Model\Library\LibraryCheckStatus;
use App\AnimeBundle\Model\Library\RelinkPlan;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\SeasonFolderOperationRepository;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\Library\AnimeLibraryChecker;
use App\AnimeBundle\Service\Library\LibraryRelinker;
use App\AnimeBundle\Service\Library\LibraryScanner;
use App\AnimeBundle\Service\Reorganization\LibraryFiles;
use App\Tests\AnimeBundle\AnimeDownloadTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Relink on a real temporary library: what the preview says for each row, what execution changes (only the record,
 * plus the state and the leftover pieces of a download that never completed here) and what it refuses.
 */
class LibraryRelinkerTest extends AnimeDownloadTestCase
{
    private const int MAL_ID = 999;
    private const string TEMP = '/0000-temp';
    private const string SEASON = '/Show/Stagione 1';

    /** @var list<EpisodeDownload> */
    private array $downloads = [];
    private ?SeasonFolderOperation $pending = null;
    /** @var list<array{0: ?string, 1: ?int}> checks asked for the "next" proposals */
    private array $checks = [];
    private bool $checkFails = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->filmDir = dirname($this->libraryDir) . '/films';
        new Filesystem()->mkdir([$this->libraryDir . self::TEMP, $this->libraryDir . self::SEASON, $this->filmDir]);
    }

    public function testAFilmMovedByHandIsRelinkedIntoTheFilmsLibrary(): void
    {
        $download = $this->missing(1, self::TEMP, 'Suzume_Movie_SUB_ITA.mp4');
        new Filesystem()->dumpFile($this->filmDir . '/Suzume (2022)/Suzume_Movie_SUB_ITA.mp4', 'film');
        // The same name in the series library would be another file
        $this->writeFile('/Suzume (2022)', 'Other.mp4');
        $row = ['download_id' => $download->getId(), 'library' => 'films', 'folder' => '/Suzume (2022)', 'file' => 'Suzume_Movie_SUB_ITA.mp4'];

        $plan = $this->relinker()->preview([$row]);

        self::assertTrue($plan->canApply(), json_encode($plan->toArray()));
        $preview = $plan->toArray()['rows'][0];
        self::assertSame(['series', 'films', 0, 4], [$preview['library'], $preview['target_library'], $preview['offset'], $preview['target_size']]);

        $result = $this->relinker()->execute([$row], $plan->fingerprint);

        self::assertSame([Library::films, '/Suzume (2022)', 'Suzume_Movie_SUB_ITA.mp4'], [$download->getLibrary(), $download->getFolder(), $download->getFile()]);
        self::assertSame('films', $result['applied'][0]['library']);
        self::assertSame('film', file_get_contents($this->filmDir . '/Suzume (2022)/Suzume_Movie_SUB_ITA.mp4'), 'no file moves');
    }

    public function testAPartNamedByHandFitsWithoutWarning(): void
    {
        $part1 = $this->missing(1, self::TEMP, 'Kaguya_Ep_01_SUB_ITA.mp4');
        $part2 = $this->missing(2, self::TEMP, 'Kaguya_Ep_02_SUB_ITA.mp4');
        new Filesystem()->dumpFile($this->filmDir . '/Kaguya (2022)/Kaguya_SUB_ITA_part2.mp4', 'x');

        $plan = $this->relinker()->preview([['download_id' => $part2->getId(), 'library' => 'films', 'folder' => '/Kaguya (2022)', 'file' => 'Kaguya_SUB_ITA_part2.mp4']]);

        self::assertSame(0, $plan->rows[0]->offset);
        self::assertSame([], $this->codes($plan->rows[0]->warnings));
        self::assertNotNull($part1);
    }

    public function testTheSameFileInTheOtherLibraryIsNotTheChosenOne(): void
    {
        $download = $this->missing(1, self::TEMP, 'Suzume_Movie_SUB_ITA.mp4');
        // Only in the series library
        $this->writeFile('/Suzume (2022)', 'Suzume_Movie_SUB_ITA.mp4');

        $plan = $this->relinker()->preview([['download_id' => $download->getId(), 'library' => 'films', 'folder' => '/Suzume (2022)', 'file' => 'Suzume_Movie_SUB_ITA.mp4']]);

        self::assertSame(['target_missing'], $this->codes($plan->rows[0]->errors));
        self::assertStringContainsString('Films library: /Suzume (2022)/Suzume_Movie_SUB_ITA.mp4', $plan->rows[0]->errors[0]->message);
        self::assertSame([], $this->relinker()->unownedFiles(Library::films, '/Suzume (2022)')['files']);
        self::assertSame(['Suzume_Movie_SUB_ITA.mp4'], array_column($this->relinker()->unownedFiles(Library::series, '/Suzume (2022)')['files'], 'file'));
    }

    public function testThePreviewExplainsEachRow(): void
    {
        $download = $this->missing(1, self::TEMP);
        $this->writeFile(self::SEASON, 'Show_Ep_13_SUB_ITA.mp4', 'thirteen');

        $plan = $this->relinker()->preview([$this->row($download, self::SEASON, 'Show_Ep_13_SUB_ITA.mp4')]);

        self::assertTrue($plan->canApply());
        $row = $plan->toArray()['rows'][0];
        self::assertSame(['state' => 'completed', 'state_after' => 'completed', 'folder' => self::TEMP, 'file' => 'Show_Ep_01_SUB_ITA.mp4', 'file_status' => 'missing'],
            array_intersect_key($row, array_flip(['folder', 'file', 'file_status', 'state', 'state_after'])));
        self::assertSame(12, $row['offset']);
        self::assertSame(8, $row['target_size']);
        self::assertSame([], $row['errors']);
        self::assertSame([], $row['warnings']);
        self::assertSame('myanimelist:999', $row['series_key']);
        self::assertSame(['rows' => 1, 'become_completed' => 0, 'pieces' => 0, 'manual' => 0], $plan->toArray()['summary']);
    }

    /**
     * A name the provider originals never give (an OVA renamed to cover two Plex episodes) can be picked by hand,
     * with a warning.
     */
    public function testAManualPickIsAWarning(): void
    {
        $download = $this->missing(1, self::TEMP, 'Show_OVA_01_SUB_ITA.mp4');
        $this->writeFile('/Show/Stagione 0', 'Show2_OVA_32-33_SUB_ITA.mp4');

        $plan = $this->relinker()->preview([$this->row($download, '/Show/Stagione 0', 'Show2_OVA_32-33_SUB_ITA.mp4')]);

        self::assertTrue($plan->canApply());
        self::assertNull($plan->rows[0]->offset);
        self::assertSame(['manual'], $this->codes($plan->rows[0]->warnings));
        self::assertSame(1, $plan->toArray()['summary']['manual']);
    }

    public function testRowsThatCannotBeRelinked(): void
    {
        $present = $this->missing(1, self::TEMP);
        $this->writeFile(self::TEMP, 'Show_Ep_01_SUB_ITA.mp4');
        $running = $this->missing(2, self::TEMP, state: EpisodeDownloadState::downloading);
        $owner = $this->missing(3, self::SEASON, 'Show_Ep_15_SUB_ITA.mp4');
        $this->writeFile(self::SEASON, 'Show_Ep_15_SUB_ITA.mp4');
        $toOwned = $this->missing(4, self::TEMP);
        $toMissing = $this->missing(5, self::TEMP);
        $this->writeFile(self::TEMP, 'target.bin');
        symlink($this->libraryDir . self::TEMP . '/target.bin', $this->libraryDir . self::SEASON . '/Show_Ep_18_SUB_ITA.mp4');
        $toLink = $this->missing(6, self::TEMP);
        $toHidden = $this->missing(7, self::TEMP);
        $this->writeFile(self::SEASON, '.Show_Ep_19_SUB_ITA.mp4');

        $plan = $this->relinker()->preview([
            $this->row($present, self::SEASON, 'Show_Ep_13_SUB_ITA.mp4'),
            $this->row($running, self::SEASON, 'Show_Ep_14_SUB_ITA.mp4'),
            $this->row($toOwned, self::SEASON, 'Show_Ep_15_SUB_ITA.mp4'),
            $this->row($toMissing, self::SEASON, 'Show_Ep_17_SUB_ITA.mp4'),
            $this->row($toLink, self::SEASON, 'Show_Ep_18_SUB_ITA.mp4'),
            $this->row($toHidden, self::SEASON, '.Show_Ep_19_SUB_ITA.mp4'),
            ['download_id' => 404, 'folder' => self::SEASON, 'file' => 'x.mp4'],
        ]);

        self::assertFalse($plan->canApply());
        $codes = array_map(fn($row) => $this->codes($row->errors), $plan->rows);
        self::assertContains('not_missing', $codes[0]);
        self::assertContains('state', $codes[1]);
        self::assertSame(['target_owned'], $codes[2]);
        self::assertSame(['target_missing'], $codes[3]);
        self::assertSame(['target_invalid'], $codes[4]);
        self::assertSame(['target_invalid'], $codes[5]);
        self::assertSame(['download_not_found'], $codes[6]);
    }

    /**
     * A request built by hand cannot point a record to a file that is not a video, nor to a file still being
     * downloaded, nor choose the same download twice.
     */
    public function testOnlyFinishedVideoFilesAndOneRowPerDownload(): void
    {
        $notes = $this->missing(1, self::TEMP);
        $this->writeFile(self::SEASON, 'notes.txt');
        $downloading = $this->missing(2, self::TEMP);
        $this->writeFile(self::SEASON, 'Other_Ep_03_SUB_ITA.mp4');
        $this->writeFile(self::SEASON, 'Other_Ep_03_SUB_ITA.mp4.part');
        $piece = $this->missing(3, self::TEMP);
        $this->writeFile(self::SEASON, 'Other_Ep_04_SUB_ITA.mp4.part');
        $twice = $this->missing(4, self::TEMP);
        $this->writeFile(self::SEASON, 'Show_Ep_16_SUB_ITA.mp4');
        $this->writeFile(self::SEASON, 'Show_Ep_99_SUB_ITA.mp4');

        $plan = $this->relinker()->preview([
            $this->row($notes, self::SEASON, 'notes.txt'),
            $this->row($downloading, self::SEASON, 'Other_Ep_03_SUB_ITA.mp4'),
            $this->row($piece, self::SEASON, 'Other_Ep_04_SUB_ITA.mp4.part'),
            $this->row($twice, self::SEASON, 'Show_Ep_16_SUB_ITA.mp4'),
            $this->row($twice, self::SEASON, 'Show_Ep_99_SUB_ITA.mp4'),
        ]);

        self::assertSame(['target_invalid'], $this->codes($plan->rows[0]->errors));
        self::assertStringContainsString('still being downloaded', $plan->rows[1]->errors[0]->message);
        self::assertSame(['target_invalid'], $this->codes($plan->rows[2]->errors));
        self::assertSame(['duplicate_download'], $this->codes($plan->rows[3]->errors));
        self::assertSame(['duplicate_download'], $this->codes($plan->rows[4]->errors));
    }

    /**
     * Another record points to the same file (a duplicate): the pieces named after the file may be its own, so only
     * the ones named after this download's id are deleted.
     */
    public function testPiecesSharedWithAnotherRecordAreKept(): void
    {
        $failed = $this->missing(8, self::TEMP, state: EpisodeDownloadState::error_downloading);
        $other = $this->missing(8, self::TEMP, state: EpisodeDownloadState::created);
        $this->writeFile(self::TEMP, 'Show_Ep_08_SUB_ITA.mp4.part', 'being written by the other');
        $this->writeFile(self::TEMP, '.redownload-' . $failed->getId() . '-Show_Ep_08_SUB_ITA.mp4.part', 'mine');
        $this->writeFile(self::SEASON, 'Show_Ep_20_SUB_ITA.mp4');
        $relinker = $this->relinker();
        $rows = [$this->row($failed, self::SEASON, 'Show_Ep_20_SUB_ITA.mp4')];

        $plan = $relinker->preview($rows);
        self::assertSame(['.redownload-' . $failed->getId() . '-Show_Ep_08_SUB_ITA.mp4.part'], array_column($plan->rows[0]->pieces, 'file'));
        self::assertContains('shared_pieces', $this->codes($plan->rows[0]->warnings));
        self::assertStringContainsString('#' . $other->getId(), $plan->rows[0]->warnings[array_search('shared_pieces', $this->codes($plan->rows[0]->warnings), true)]->message);

        $relinker->execute($rows, $plan->fingerprint);

        self::assertSame('being written by the other', $this->readFile(self::TEMP, 'Show_Ep_08_SUB_ITA.mp4.part'));
        self::assertNull($this->readFile(self::TEMP, '.redownload-' . $failed->getId() . '-Show_Ep_08_SUB_ITA.mp4.part'));
    }

    public function testAFolderBehindASymbolicLinkOutsideTheLibraryIsRefused(): void
    {
        $download = $this->missing(1, self::TEMP);
        $outside = dirname($this->libraryDir) . '/outside';
        new Filesystem()->dumpFile($outside . '/Show_Ep_13_SUB_ITA.mp4', 'x');
        symlink($outside, $this->libraryDir . '/Show/ext');

        $plan = $this->relinker()->preview([$this->row($download, '/Show/ext', 'Show_Ep_13_SUB_ITA.mp4')]);

        self::assertSame(['target_missing'], $this->codes($plan->rows[0]->errors));
        self::assertFalse($this->relinker()->unownedFiles(Library::series, '/Show/ext')['exists']);
    }

    public function testAFailingCheckAfterTheRelinkOnlyLosesTheProposal(): void
    {
        $download = $this->missing(1, self::TEMP);
        $this->writeFile(self::SEASON, 'Show_Ep_13_SUB_ITA.mp4');
        $this->checkFails = true;
        $relinker = $this->relinker();
        $rows = [$this->row($download, self::SEASON, 'Show_Ep_13_SUB_ITA.mp4')];

        $result = $relinker->execute($rows, $relinker->preview($rows)->fingerprint);

        self::assertSame('Show_Ep_13_SUB_ITA.mp4', $download->getFile());
        self::assertNull($result['next'][0]['association']);
    }

    public function testTwoRowsOnTheSameFileAreRefused(): void
    {
        $first = $this->missing(1, self::TEMP);
        $second = $this->missing(2, self::TEMP);
        $this->writeFile(self::SEASON, 'Show_Ep_13_SUB_ITA.mp4');

        $plan = $this->relinker()->preview([
            $this->row($first, self::SEASON, 'Show_Ep_13_SUB_ITA.mp4'),
            $this->row($second, self::SEASON, 'Show_Ep_13_SUB_ITA.mp4'),
        ]);

        self::assertSame(['same_target'], $this->codes($plan->rows[0]->errors));
        self::assertSame(['same_target'], $this->codes($plan->rows[1]->errors));
        self::assertContains('mixed_offsets', $this->codes($plan->warnings), 'episode 2 with "Ep_13" is offset 11');
    }

    public function testRelinkChangesOnlyWhereTheRecordPoints(): void
    {
        $download = $this->missing(1, self::TEMP);
        $download->setRemovedAt(new \DateTime('-1 day'));
        $this->writeFile(self::SEASON, 'Show_Ep_13_SUB_ITA.mp4', 'thirteen');
        $relinker = $this->relinker();
        $rows = [$this->row($download, self::SEASON, 'Show_Ep_13_SUB_ITA.mp4')];

        $result = $relinker->execute($rows, $relinker->preview($rows)->fingerprint);

        self::assertSame(self::SEASON, $download->getFolder());
        self::assertSame('Show_Ep_13_SUB_ITA.mp4', $download->getFile());
        self::assertSame('1', $download->getEpisode(), 'the episode numbers are the season folder\'s job');
        self::assertSame('Show_Ep_01_SUB_ITA.mp4', $download->getOriginalFile());
        self::assertNull($download->getRemovedAt());
        self::assertSame('thirteen', $this->readFile(self::SEASON, 'Show_Ep_13_SUB_ITA.mp4'), 'no file moves');
        self::assertSame([['download_id' => $download->getId(), 'library' => 'series', 'folder' => self::SEASON, 'file' => 'Show_Ep_13_SUB_ITA.mp4', 'state' => 'completed']], $result['applied']);
        // The season folder that now fits, from a fresh check of the series
        self::assertSame([['myanimelist', self::MAL_ID]], $this->checks);
        self::assertSame(['kind' => 'association_differs', 'folder' => self::SEASON, 'offset' => 12, 'create' => true, 'files_to_move' => 0, 'records' => 1], $result['next'][0]['association']);
    }

    /**
     * A download that failed or was cancelled here, whose episode was placed by hand: it becomes completed with a "relink" attempt,
     * and the pieces of its failed download are deleted.
     */
    #[TestWith([EpisodeDownloadState::error_downloading])]
    #[TestWith([EpisodeDownloadState::cancelled])]
    public function testAFailedDownloadBecomesCompletedAndItsPiecesAreDeleted(EpisodeDownloadState $state): void
    {
        $download = $this->missing(8, self::TEMP, state: $state);
        $this->writeFile(self::TEMP, 'Show_Ep_08_SUB_ITA.mp4.part', 'half');
        $this->writeFile(self::TEMP, 'Show_Ep_08_SUB_ITA.mp4.part-Frag3', 'frag');
        $this->writeFile(self::SEASON, 'Show_Ep_20_SUB_ITA.mp4');
        $relinker = $this->relinker();
        $rows = [$this->row($download, self::SEASON, 'Show_Ep_20_SUB_ITA.mp4')];

        $plan = $relinker->preview($rows);
        self::assertSame(['becomes_completed'], $this->codes($plan->rows[0]->warnings));
        self::assertEqualsCanonicalizing(['Show_Ep_08_SUB_ITA.mp4.part', 'Show_Ep_08_SUB_ITA.mp4.part-Frag3'], array_column($plan->rows[0]->pieces, 'file'));

        $result = $relinker->execute($rows, $plan->fingerprint);

        self::assertSame(EpisodeDownloadState::completed, $download->getState());
        self::assertNotNull($download->getCompleted());
        self::assertSame(EpisodeDownloadState::completed, $download->getLastAttempt()->getState());
        self::assertSame(LibraryRelinker::WORKER, $download->getLastAttempt()->getWorker());
        self::assertNull($this->readFile(self::TEMP, 'Show_Ep_08_SUB_ITA.mp4.part'));
        self::assertNull($this->readFile(self::TEMP, 'Show_Ep_08_SUB_ITA.mp4.part-Frag3'));
        self::assertSame([], $result['warnings']);
    }

    public function testAChangedFileRefusesTheRelinkWithTheNewPreview(): void
    {
        $download = $this->missing(1, self::TEMP);
        $this->writeFile(self::SEASON, 'Show_Ep_13_SUB_ITA.mp4', 'thirteen');
        $relinker = $this->relinker();
        $rows = [$this->row($download, self::SEASON, 'Show_Ep_13_SUB_ITA.mp4')];
        $fingerprint = $relinker->preview($rows)->fingerprint;

        // Another file under that name after the preview
        unlink($this->libraryDir . self::SEASON . '/Show_Ep_13_SUB_ITA.mp4');
        $this->writeFile(self::SEASON, 'Show_Ep_13_SUB_ITA.mp4', 'another file');

        try {
            $relinker->execute($rows, $fingerprint);
            self::fail('A changed file must refuse the relink');
        } catch (LibraryFixConflictException $e) {
            self::assertTrue($e->getPreview()['can_apply']);
            self::assertNotSame($fingerprint, $e->getPreview()['fingerprint']);
        }
        self::assertSame(self::TEMP, $download->getFolder());
    }

    public function testAnUnreachableLibraryOrAPendingOperationIsAnError(): void
    {
        $download = $this->missing(1, self::TEMP);
        $this->pending = new SeasonFolderOperation(\App\AnimeBundle\Model\Reorganization\ReorganizationKind::create, 'myanimelist', self::MAL_ID, 'x');
        self::assertSame(['operation_pending'], $this->codes($this->relinker()->preview([$this->row($download, self::SEASON, 'x.mp4')])->errors));

        $this->pending = null;
        new Filesystem()->remove($this->libraryDir . self::TEMP);
        $plan = $this->relinker()->preview([$this->row($download, self::SEASON, 'x.mp4')]);
        self::assertSame(['library_unreachable'], $this->codes($plan->errors));
        self::assertFalse($plan->canApply());
    }

    public function testTheVideoFilesOfAFolderThatNoDownloadUses(): void
    {
        $this->missing(1, self::SEASON, 'Show_Ep_01_SUB_ITA.mp4');
        $this->writeFile(self::SEASON, 'Show_Ep_01_SUB_ITA.mp4');
        $this->writeFile(self::SEASON, 'show_ep_01_sub_ita.mp4');
        $this->writeFile(self::SEASON, 'Show_Ep_02_SUB_ITA.mp4');
        $this->writeFile(self::SEASON, 'Show_Ep_03_SUB_ITA.mp4');
        $this->writeFile(self::SEASON, 'Show_Ep_03_SUB_ITA.mp4.part');
        $this->writeFile(self::SEASON, '.hidden.mp4');
        $this->writeFile(self::SEASON, 'notes.txt');

        $listing = $this->relinker()->unownedFiles(Library::series, self::SEASON . '/');

        self::assertTrue($listing['exists']);
        self::assertSame(self::SEASON, $listing['folder']);
        self::assertSame(['show_ep_01_sub_ita.mp4', 'Show_Ep_02_SUB_ITA.mp4'], array_column($listing['files'], 'file'));
        self::assertFalse($this->relinker()->unownedFiles(Library::series, '/Nope')['exists']);
    }

    private function relinker(): LibraryRelinker
    {
        $repository = $this->createStub(EpisodeDownloadRepository::class);
        $repository->method('find')->willReturnCallback(fn(int $id): ?EpisodeDownload => array_find($this->downloads, static fn(EpisodeDownload $d) => $d->getId() === $id));
        $repository->method('findSeriesDownloads')->willReturnCallback(fn(): array => $this->downloads);
        $repository->method('findByFolderAndFile')->willReturnCallback(fn(Library $library, string $folder, string $file): array => array_values(array_filter(
            $this->downloads, static fn(EpisodeDownload $d) => $d->getLibrary() === $library && $d->getFolder() === $folder && $d->getFile() === $file)));
        $repository->method('findBy')->willReturnCallback(fn(array $criteria): array => array_values(array_filter(
            $this->downloads, static fn(EpisodeDownload $d) => $d->getLibrary() === ($criteria['library'] ?? Library::series) && strcasecmp((string) $d->getFolder(), $criteria['folder']) === 0)));
        $operations = $this->createStub(SeasonFolderOperationRepository::class);
        $operations->method('findPending')->willReturnCallback(fn(): ?SeasonFolderOperation => $this->pending);

        $checker = $this->createStub(AnimeLibraryChecker::class);
        $checker->method('check')->willReturnCallback(function (?string $tracker, ?int $trackerId): LibraryCheckReport {
            $this->checks[] = [$tracker, $trackerId];
            if ($this->checkFails) {
                throw new \RuntimeException('disk error');
            }
            $series = new LibraryCheckSeries("$tracker:$trackerId", $tracker, $trackerId, null, null, 'Show', true, null);
            $series->association = ['kind' => 'association_differs', 'folder' => self::SEASON, 'offset' => 12, 'create' => true, 'files_to_move' => 0, 'records' => 1];

            return new LibraryCheckReport(LibraryCheckStatus::ok, null, new \DateTimeImmutable(), 1, series: [$series]);
        });

        return new LibraryRelinker(
            $repository,
            $operations,
            new LibraryScanner(new LibraryRoots($this->libraryDir, $this->filmDir), self::TEMP),
            new LibraryFiles(new LibraryRoots($this->libraryDir, $this->filmDir)),
            new EpisodeNumberCalculator(),
            $this->guard,
            $checker,
            $this->entityManager(...$this->downloads),
            new NullLogger(),
        );
    }

    private function missing(int $page, string $folder, ?string $file = null, EpisodeDownloadState $state = EpisodeDownloadState::completed): EpisodeDownload
    {
        $file ??= sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page);
        $download = $this->storedDownload(self::MAL_ID, (string) $page, $state, folder: $folder, file: $file);
        $this->downloads[] = $download;

        return $download;
    }

    /**
     * @return array{download_id: int, folder: string, file: string}
     */
    private function row(EpisodeDownload $download, string $folder, string $file): array
    {
        return ['download_id' => $download->getId(), 'folder' => $folder, 'file' => $file];
    }

    /**
     * @param list<\App\AnimeBundle\Model\Library\LibraryFixIssue> $issues
     * @return list<string>
     */
    private function codes(array $issues): array
    {
        return array_map(static fn($issue) => $issue->code, $issues);
    }
}
