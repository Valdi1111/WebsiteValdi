<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Entity\SeasonFolderOperation;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\LibraryCheckReport;
use App\AnimeBundle\Model\Library\LibraryCheckSeries;
use App\AnimeBundle\Model\Library\LibraryCheckStatus;
use App\AnimeBundle\Model\Library\LibraryFileStatus;
use App\AnimeBundle\Model\Library\LibraryRecord;
use App\AnimeBundle\Model\Reorganization\ReorganizationKind;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SeasonFolderOperationRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\Library\AnimeLibraryChecker;
use App\AnimeBundle\Service\Library\LibraryScanner;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The library check on a real temporary library: classes, candidates, proposals and notes, case by case
 * (see PLAN cases A, B1, B2, B3, C and the "Library check" section of the bundle README).
 */
class AnimeLibraryCheckerTest extends TestCase
{
    private const string TEMP = '/0000-temp';
    private const string PART_1 = '/Show/Stagione 1';
    private const string PART_2 = '/Show/Stagione 2';
    private const string FILM = '/Suzume no Tojimari (2022)';

    private string $base;
    /** The films library: "films" next to the series one, read only when $withFilms */
    private string $films;
    private bool $withFilms = false;
    private Filesystem $fs;
    /** @var list<LibraryRecord> */
    private array $records = [];
    /** @var list<SeasonFolder> */
    private array $seasons = [];
    /** @var array<string, string> */
    private array $titles = ['myanimelist:1' => 'Show part 2', 'myanimelist:2' => 'Show part 1'];
    private ?SeasonFolderOperation $pending = null;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->base = sys_get_temp_dir() . '/anime-library-check-' . bin2hex(random_bytes(4));
        $this->films = $this->base . '-films';
        $this->fs->mkdir([$this->base . self::TEMP, $this->base . self::PART_1, $this->base . self::PART_2]);
    }

    protected function tearDown(): void
    {
        $this->fs->remove([$this->base, $this->films]);
    }

    public function testAFilmMovedByHandIntoTheFilmsLibraryIsFoundAndGetsItsFolder(): void
    {
        $this->withFilms = true;
        // A film downloaded to the temp folder, moved by hand into its "Title (Year)" folder with the provider name
        $this->record(1, EpisodeDownloadState::completed, self::TEMP, 'SuzumeNoTojimari_Movie_SUB_ITA.mp4', '1', onDisk: false);
        $this->fs->dumpFile($this->films . self::FILM . '/SuzumeNoTojimari_Movie_SUB_ITA.mp4', 'x');
        // A loose film with no record at the root of the films library is nobody's business
        $this->fs->dumpFile($this->films . '/Other_Movie_SUB_ITA.mp4', 'x');

        $series = $this->onlySeries($this->check());

        self::assertSame(['moved'], $this->classes($series));
        // A single download (a film) with a single candidate is enough for a proposal: the relink row starts ticked
        self::assertSame(['library' => 'films', 'folder' => self::FILM, 'offset' => 0, 'parts' => false, 'explained' => 1, 'missing' => 1], $series->relink['proposal']);
        $candidates = $this->recordOf($series, 1)['candidates'];
        self::assertSame([['films', self::FILM, 'SuzumeNoTojimari_Movie_SUB_ITA.mp4', 0]],
            array_map(static fn(array $c): array => [$c['library'], $c['folder'], $c['file'], $c['offset']], $candidates));
        self::assertSame(2, $this->check()->toArray()['library']['unowned_videos'], 'both libraries are read');
        self::assertSame(['series', 'films'], $this->check()->toArray()['libraries']);
    }

    public function testARelinkedFilmProposesItsFolderInTheFilmsLibrary(): void
    {
        $this->withFilms = true;
        $this->records[] = $this->makeRecord(1, EpisodeDownloadState::completed, self::FILM, 'SuzumeNoTojimari_Movie_SUB_ITA.mp4', '1', library: Library::films);
        $this->fs->dumpFile($this->films . self::FILM . '/SuzumeNoTojimari_Movie_SUB_ITA.mp4', 'x');
        // The same name in the series library is another file
        $this->file(self::TEMP, 'SuzumeNoTojimari_Movie_SUB_ITA.mp4');

        $series = $this->onlySeries($this->check());

        self::assertSame(['kind' => 'association_differs', 'library' => 'films', 'folder' => self::FILM, 'offset' => 0, 'parts' => false, 'create' => true, 'files_to_move' => 0, 'records' => 1], $series->association);
        // Nothing is wrong with the record: the series is listed by its note, with no problem
        self::assertSame([], $this->classes($series));
        self::assertSame('association_fits', $series->notes[0]['type']);
        self::assertStringContainsString('Films library: ' . self::FILM . ' (a film)', $series->notes[0]['message']);
        self::assertFalse($this->check()->hasIssues());
    }

    public function testRecordsThatAlreadyFitAFolderWithoutSeasonFolderGetANote(): void
    {
        // Relinked after a move by hand without renaming: records and files agree, but new downloads go to the temp folder
        foreach ([1, 2] as $page) {
            $this->completed($page, self::PART_1, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page), (string) $page);
        }

        $series = $this->onlySeries($this->check());

        // A note, not a problem: the same happens after a season folder is deleted keeping the files
        self::assertSame([], $this->classes($series));
        self::assertSame(['kind' => 'association_differs', 'library' => 'series', 'folder' => self::PART_1, 'offset' => 0, 'parts' => false, 'create' => true, 'files_to_move' => 0, 'records' => 2], $series->association);
        self::assertSame('association_fits', $series->notes[0]['type']);
        self::assertStringContainsString('the anime has no season folder', $series->notes[0]['message']);
    }

    /**
     * A film of a numbered series of films: the provider names it "_Movie_04_" while its page has a single episode 1.
     * Its file moved by hand with that exact name is offset 0 (the name kept byte for byte), and it is proposed even
     * though the other films of the series, with the same name scheme and no record, are candidates with an offset.
     */
    public function testANumberedFilmMovedByHandWithItsProviderNameIsProposed(): void
    {
        $this->withFilms = true;
        $this->record(1, EpisodeDownloadState::completed, self::TEMP, 'CrownHandler_Movie_04_SUB_ITA.mp4', '1', onDisk: false);
        $this->fs->dumpFile($this->films . '/Crown Handler 4 (2025)/CrownHandler_Movie_04_SUB_ITA.mp4', 'x');
        $this->fs->dumpFile($this->films . '/Crown Handler 3 (2023)/CrownHandler_Movie_03_SUB_ITA.mp4', 'x');
        $this->fs->dumpFile($this->films . '/Crown Handler 2 (2021)/CrownHandler_Movie_02_SUB_ITA.mp4', 'x');

        $series = $this->onlySeries($this->check());

        self::assertSame(['moved'], $this->classes($series));
        self::assertSame(['library' => 'films', 'folder' => '/Crown Handler 4 (2025)', 'offset' => 0, 'parts' => false, 'explained' => 1, 'missing' => 1], $series->relink['proposal']);
        self::assertSame([], $series->relink['alternatives']);
        // The proposed file is the only candidate left, ticked in the relink
        self::assertSame([['/Crown Handler 4 (2025)', 'CrownHandler_Movie_04_SUB_ITA.mp4', 0, true]],
            array_map(static fn(array $c): array => [$c['folder'], $c['file'], $c['offset'], $c['proposed']], $this->recordOf($series, 1)['candidates']));

        // Without its own file, the other films are candidates with an offset, and none is proposed (as before)
        $this->fs->remove($this->films . '/Crown Handler 4 (2025)');
        $series = $this->onlySeries($this->check());
        self::assertNull($series->relink['proposal']);
        self::assertSame([], $series->relink['alternatives']);
        $candidates = array_map(static fn(array $c): array => [$c['folder'], $c['offset']], $this->recordOf($series, 1)['candidates']);
        sort($candidates);
        self::assertSame([['/Crown Handler 2 (2021)', 1], ['/Crown Handler 3 (2023)', 2]], $candidates);
    }

    /**
     * The provider name of a film found in two places: nothing says which one is the film, so nothing is proposed.
     */
    public function testAFilmFoundInTwoPlacesWithItsProviderNameIsNotProposed(): void
    {
        $this->withFilms = true;
        $this->record(1, EpisodeDownloadState::completed, self::TEMP, 'CrownHandler_Movie_04_SUB_ITA.mp4', '1', onDisk: false);
        $this->fs->dumpFile($this->films . '/Crown Handler 4 (2025)/CrownHandler_Movie_04_SUB_ITA.mp4', 'x');
        $this->file(self::PART_1, 'CrownHandler_Movie_04_SUB_ITA.mp4');
        $this->fs->dumpFile($this->films . '/Crown Handler 3 (2023)/CrownHandler_Movie_03_SUB_ITA.mp4', 'x');

        $series = $this->onlySeries($this->check());

        self::assertSame(['moved'], $this->classes($series));
        self::assertNull($series->relink['proposal']);
        self::assertSame([], $series->relink['alternatives']);
        $candidates = array_map(static fn(array $c): array => [$c['library'], $c['folder'], $c['offset']], $this->recordOf($series, 1)['candidates']);
        sort($candidates);
        self::assertSame([['films', '/Crown Handler 3 (2023)', 2], ['films', '/Crown Handler 4 (2025)', 0], ['series', self::PART_1, 0]], $candidates);
    }

    /**
     * A lone special with a season folder at offset 12: a file just where the season folder puts it is as likely as the
     * provider name found elsewhere, so nothing is proposed and neither file is blocking (as before).
     */
    public function testAFilmFileAtItsSeasonFolderPlaceKeepsTheExactNameFromBeingProposed(): void
    {
        $this->association(1, self::PART_1, 12);
        $this->record(1, EpisodeDownloadState::completed, self::TEMP, 'Show_OVA_01_SUB_ITA.mp4', '1', onDisk: false);
        $this->file(self::PART_1, 'Show_OVA_13_SUB_ITA.mp4');
        $this->file(self::PART_2, 'Show_OVA_01_SUB_ITA.mp4');

        $series = $this->onlySeries($this->check());

        self::assertSame(['moved'], $this->classes($series));
        self::assertNull($series->relink['proposal']);
        $candidates = array_map(static fn(array $c): array => [$c['folder'], $c['offset']], $this->recordOf($series, 1)['candidates']);
        sort($candidates);
        self::assertSame([[self::PART_1, 12], [self::PART_2, 0]], $candidates);

        // Without the file at the season folder place, the provider name is proposed
        $this->fs->remove($this->base . self::PART_1 . '/Show_OVA_13_SUB_ITA.mp4');
        self::assertSame(['library' => 'series', 'folder' => self::PART_2, 'offset' => 0, 'parts' => false, 'explained' => 1, 'missing' => 1], $this->onlySeries($this->check())->relink['proposal']);
    }

    /**
     * A numbered film relinked into its folder of the films library: the films season folder that fits it is proposed,
     * and once it is applied nothing is left to report (no note about the number in its name).
     */
    public function testARelinkedNumberedFilmFitsItsFilmsSeasonFolder(): void
    {
        $this->withFilms = true;
        $this->records[] = $this->makeRecord(1, EpisodeDownloadState::completed, '/Crown Handler 4 (2025)', 'CrownHandler_Movie_04_SUB_ITA.mp4', '1', library: Library::films);
        $this->fs->dumpFile($this->films . '/Crown Handler 4 (2025)/CrownHandler_Movie_04_SUB_ITA.mp4', 'x');

        $series = $this->onlySeries($this->check());
        self::assertSame(['kind' => 'association_differs', 'library' => 'films', 'folder' => '/Crown Handler 4 (2025)', 'offset' => 0, 'parts' => false, 'create' => true, 'files_to_move' => 0, 'records' => 1], $series->association);

        $this->seasons[] = new SeasonFolder()->setId(1)->setTracker('myanimelist')->setLibrary(Library::films)->setFolder('/Crown Handler 4 (2025)');
        self::assertSame([], $this->check()->series);
    }

    public function testAFilmAtTheRootOfTheFilmsLibraryGetsNoProposal(): void
    {
        $this->withFilms = true;
        $this->records[] = $this->makeRecord(1, EpisodeDownloadState::completed, '/', 'SuzumeNoTojimari_Movie_SUB_ITA.mp4', '1', library: Library::films);
        $this->fs->dumpFile($this->films . '/SuzumeNoTojimari_Movie_SUB_ITA.mp4', 'x');

        $series = $this->onlySeries($this->check());

        self::assertNull($series->association);
        self::assertSame(['misaligned'], $this->classes($series));
    }

    public function testThePartsOfAFilmMovedByHandAreFoundAndProposeAFilmInParts(): void
    {
        $this->withFilms = true;
        foreach ([1, 2] as $page) {
            $this->record($page, EpisodeDownloadState::completed, self::TEMP, sprintf('Kaguya_Ep_%02d_SUB_ITA.mp4', $page), (string) $page, onDisk: false);
            $this->fs->dumpFile($this->films . self::FILM . sprintf('/Kaguya_SUB_ITA_part%d.mp4', $page), 'x');
        }

        $series = $this->onlySeries($this->check());

        self::assertSame(['library' => 'films', 'folder' => self::FILM, 'offset' => 0, 'parts' => true, 'explained' => 2, 'missing' => 2], $series->relink['proposal']);
        self::assertTrue($this->recordOf($series, 2)['candidates'][0]['parts']);
        self::assertSame('Kaguya_SUB_ITA_part2.mp4', $this->recordOf($series, 2)['candidates'][0]['file']);

        // Relinked there: the season folder that fits is a film in parts
        $this->records = [];
        foreach ([1, 2] as $page) {
            $this->records[] = $this->makeRecord($page, EpisodeDownloadState::completed, self::FILM, sprintf('Kaguya_SUB_ITA_part%d.mp4', $page), (string) $page, originalFile: sprintf('Kaguya_Ep_%02d_SUB_ITA.mp4', $page), library: Library::films);
        }
        $series = $this->onlySeries($this->check());
        self::assertSame(['kind' => 'association_differs', 'library' => 'films', 'folder' => self::FILM, 'offset' => 0, 'parts' => true, 'create' => true, 'files_to_move' => 0, 'records' => 2], $series->association);

        // With that season folder, everything fits
        $this->seasons[] = new SeasonFolder()->setId(1)->setTracker('myanimelist')->setLibrary(Library::films)->setFolder(self::FILM)->setParts(true);
        self::assertSame([], $this->check()->series);
    }

    public function testAMissingFilmsLibraryStopsTheCheck(): void
    {
        $this->withFilms = true;

        $report = $this->check();

        self::assertSame(LibraryCheckStatus::library_unreachable, $report->status);
        self::assertStringContainsString('films library folder', (string) $report->message);
    }

    public function testAnUnmountedDiskStopsTheCheck(): void
    {
        $this->fs->remove($this->base);
        $this->fs->mkdir($this->base);
        $this->record(1, EpisodeDownloadState::completed, self::TEMP, 'Show_Ep_01_SUB_ITA.mp4', '1', onDisk: false);

        $report = $this->check();

        self::assertSame(LibraryCheckStatus::library_unreachable, $report->status);
        self::assertStringContainsString('is empty: is the disk mounted?', (string) $report->message);
        self::assertSame([], $report->series);
        self::assertSame(0, array_sum($report->counts()));
    }

    public function testAMissingLibraryOrTempFolderStopsTheCheck(): void
    {
        $this->fs->remove($this->base . self::TEMP);
        self::assertStringContainsString('The temp folder /0000-temp does not exist', (string) $this->check()->message);

        $this->fs->remove($this->base);
        self::assertSame(LibraryCheckStatus::library_unreachable, $this->check()->status);
    }

    public function testAPendingSeasonFolderOperationStopsTheCheck(): void
    {
        $this->pending = $this->createStub(SeasonFolderOperation::class);
        $this->pending->method('getId')->willReturn(7);
        $this->pending->method('getKind')->willReturn(ReorganizationKind::edit);
        $this->pending->method('getTracker')->willReturn('myanimelist');
        $this->pending->method('getTrackerId')->willReturn(1);

        $report = $this->check();

        self::assertSame(LibraryCheckStatus::operation_pending, $report->status);
        self::assertStringContainsString('#7 (edit myanimelist #1) was interrupted', (string) $report->message);
    }

    public function testAnAlignedLibraryReportsNothing(): void
    {
        $this->association(2, self::PART_1, 0);
        foreach ([1, 2] as $page) {
            $this->completed($page, self::PART_1, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page), (string) $page, trackerId: 2);
        }
        $this->completed(3, self::TEMP, 'Other_Ep_01_SUB_ITA.mp4', '1', trackerId: 3);

        $report = $this->check();

        self::assertSame(LibraryCheckStatus::ok, $report->status);
        self::assertSame([], $report->series);
        self::assertFalse($report->hasIssues());
        self::assertSame(3, $report->downloads);
        self::assertSame(2, $report->seriesTotal);
    }

    /**
     * B1: part 2 never mapped, its files moved by hand from the temp folder to "Stagione 1" and renamed (+12).
     */
    public function testFilesMovedAndRenamedByHandAreFoundWithTheirFolderAndOffset(): void
    {
        foreach ([1, 2, 3] as $page) {
            $this->record($page, EpisodeDownloadState::completed, self::TEMP, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page), (string) $page, onDisk: false);
            $this->file(self::PART_1, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page + 12));
        }

        $series = $this->onlySeries($this->check());

        self::assertSame(['moved'], $this->classes($series));
        self::assertSame(['library' => 'series', 'folder' => self::PART_1, 'offset' => 12, 'parts' => false, 'explained' => 3, 'missing' => 3], $series->relink['proposal']);
        self::assertSame([], $series->relink['alternatives']);
        $first = $series->toArray()['records'][0];
        self::assertSame('missing', $first['file_status']);
        self::assertCount(1, $first['candidates']);
        self::assertSame(['library' => 'series', 'folder' => self::PART_1, 'file' => 'Show_Ep_13_SUB_ITA.mp4', 'offset' => 12, 'proposed' => true],
            array_intersect_key($first['candidates'][0], array_flip(['library', 'folder', 'file', 'offset', 'proposed'])));
    }

    /**
     * B1 after a relink: the files are in "Stagione 1" with the +12 names, the series has no season folder yet.
     */
    public function testPresentFilesProposeTheSeasonFolderThatFitsThem(): void
    {
        foreach ([1, 2] as $page) {
            $this->completed($page, self::PART_1, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page + 12), (string) $page, originalFile: sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page));
        }

        $series = $this->onlySeries($this->check());

        self::assertSame(['association_differs'], $this->classes($series));
        self::assertSame(['kind' => 'association_differs', 'library' => 'series', 'folder' => self::PART_1, 'offset' => 12, 'parts' => false, 'create' => true, 'files_to_move' => 0, 'records' => 2], $series->association);
        self::assertSame(['library' => 'series', 'folder' => self::PART_1, 'file' => 'Show_Ep_13_SUB_ITA.mp4', 'episode' => '13'], $series->toArray()['records'][0]['expected']);
    }

    /**
     * B2 after a relink: the season folder still says "Stagione 2", offset 0. Applying it would move the files back:
     * the proposal is "Stagione 1", offset 12, and the files left in "Stagione 2" are counted as moves.
     */
    public function testTheCurrentSeasonFolderIsNeverProposedWhenItDoesNotFitTheNames(): void
    {
        $this->association(1, self::PART_2, 0);
        foreach ([1, 2] as $page) {
            $this->completed($page, self::PART_1, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page + 12), (string) $page, originalFile: sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page));
        }
        // A file never moved by hand, still with the provider name
        $this->completed(3, self::PART_2, 'Show_Ep_03_SUB_ITA.mp4', '3');

        $series = $this->onlySeries($this->check());

        self::assertNull($series->association, 'the names do not share one offset: nothing can be proposed');
        self::assertSame(['misaligned'], $this->classes($series));

        // Once that file is renamed too, the proposal is "Stagione 1", offset 12, with one file to move
        $this->records[2] = $this->makeRecord(3, EpisodeDownloadState::completed, self::PART_2, 'Show_Ep_15_SUB_ITA.mp4', '3', originalFile: 'Show_Ep_03_SUB_ITA.mp4');
        $this->fs->rename($this->base . self::PART_2 . '/Show_Ep_03_SUB_ITA.mp4', $this->base . self::PART_2 . '/Show_Ep_15_SUB_ITA.mp4');
        $series = $this->onlySeries($this->check());
        self::assertSame(['kind' => 'association_differs', 'library' => 'series', 'folder' => self::PART_1, 'offset' => 12, 'parts' => false, 'create' => false, 'files_to_move' => 1, 'records' => 3], $series->association);
    }

    /**
     * The current season folder holds most files and its offset explains the names, but one file sits elsewhere:
     * applying the season folder again would move it, maybe undoing a move made by hand. Nothing is proposed.
     */
    public function testTheCurrentSeasonFolderIsNeverProposedEvenWhenItFitsTheNames(): void
    {
        $this->association(1, self::PART_2, 0);
        $this->completed(1, self::PART_2, 'Show_Ep_01_SUB_ITA.mp4', '1');
        $this->completed(2, self::PART_2, 'Show_Ep_02_SUB_ITA.mp4', '2');
        $this->completed(3, self::PART_1, 'Show_Ep_03_SUB_ITA.mp4', '3');

        $series = $this->onlySeries($this->check());

        self::assertNull($series->association);
        self::assertSame(['misaligned'], array_column($this->recordOf($series, 3)['issues'], 'class'));
        self::assertStringContainsString('applying the season folder again would move it there', $this->recordOf($series, 3)['issues'][0]['message']);
        self::assertNull($this->recordOf($series, 1));
    }

    public function testFilesSplitInEqualNumbersBetweenTwoFoldersProposeNothing(): void
    {
        $this->completed(1, self::PART_1, 'Show_Ep_13_SUB_ITA.mp4', '1', originalFile: 'Show_Ep_01_SUB_ITA.mp4');
        $this->completed(2, self::PART_2, 'Show_Ep_14_SUB_ITA.mp4', '2', originalFile: 'Show_Ep_02_SUB_ITA.mp4');

        $series = $this->onlySeries($this->check());

        self::assertNull($series->association);
        self::assertSame(['misaligned'], $this->classes($series));
        self::assertStringContainsString('split in equal numbers', $series->toArray()['records'][0]['issues'][0]['message']);
    }

    public function testALibraryFolderThatIsASymbolicLinkIsWalked(): void
    {
        foreach ([1, 2] as $page) {
            $this->record($page, EpisodeDownloadState::completed, self::TEMP, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page), (string) $page, onDisk: false);
            $this->file(self::PART_1, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page + 12));
        }
        $real = $this->base;
        $this->base = $real . '-link';
        $this->fs->symlink($real, $this->base);

        try {
            $series = $this->onlySeries($this->check());
            self::assertSame(['library' => 'series', 'folder' => self::PART_1, 'offset' => 12, 'parts' => false, 'explained' => 2, 'missing' => 2], $series->relink['proposal']);
        } finally {
            $this->fs->remove($this->base);
            $this->base = $real;
        }
    }

    /**
     * The relink proposal is about the missing files: copies with no record at the names it would give the present
     * files do not make them "blocking".
     */
    public function testTheRelinkProposalDoesNotBlockPresentFiles(): void
    {
        $this->association(1, self::PART_1, 0);
        $this->completed(1, self::PART_1, 'Show_Ep_01_SUB_ITA.mp4', '1');
        $this->completed(2, self::PART_1, 'Show_Ep_02_SUB_ITA.mp4', '2');
        // Pages 3 and 6 are missing (not consecutive, so only offset 0 explains both)
        foreach ([3, 6] as $page) {
            $this->record($page, EpisodeDownloadState::completed, self::TEMP, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page), (string) $page, onDisk: false);
        }
        foreach ([1, 2, 3, 6] as $page) {
            $this->file('/Show/Extra', sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page));
        }

        $series = $this->onlySeries($this->check());

        self::assertSame(['library' => 'series', 'folder' => '/Show/Extra', 'offset' => 0, 'parts' => false, 'explained' => 2, 'missing' => 2], $series->relink['proposal']);
        self::assertSame(['moved'], $this->classes($series));
        self::assertNull($this->recordOf($series, 1));
    }

    /**
     * Case A: the provider already offsets its file names (page 13 is "Ep_37"). Nothing is wrong, the note says
     * which offset would give the right episode numbers; once it is set the note disappears.
     */
    public function testProviderOffsetNamesOnlyGetANote(): void
    {
        $this->association(1, self::PART_1, 0);
        foreach ([13, 14] as $page) {
            $this->completed($page, self::PART_1, sprintf('DrStone4_Ep_%02d_SUB_ITA.mp4', $page + 24), (string) $page);
        }

        $report = $this->check();
        $series = $this->onlySeries($report);
        self::assertFalse($report->hasIssues());
        self::assertSame('episode_numbers', $series->notes[0]['type']);
        self::assertSame(24, $series->notes[0]['offset']);

        // With offset 24 the names still fit, and the episode numbers are those of the files
        $this->seasons = [];
        $this->association(1, self::PART_1, 24);
        $this->records = [];
        foreach ([13, 14] as $page) {
            $this->completed($page, self::PART_1, sprintf('DrStone4_Ep_%02d_SUB_ITA.mp4', $page + 24), (string) $page, episode: (string) ($page + 24));
        }
        self::assertSame([], $this->check()->series);
    }

    /**
     * A series whose provider already offsets its file names (provider episode 13 is "Ep_37"), moved by hand without
     * renaming: the candidates keep the offset of their file names, as the season folder proposal does. Only an anime
     * with a single download (a film) counts its exact provider name as offset 0.
     */
    public function testProviderOffsetNamesMovedByHandKeepTheirOffset(): void
    {
        foreach ([13, 14] as $page) {
            $this->record($page, EpisodeDownloadState::completed, self::TEMP, sprintf('DrStone4_Ep_%02d_SUB_ITA.mp4', $page + 24), (string) $page, onDisk: false);
            $this->file(self::PART_1, sprintf('DrStone4_Ep_%02d_SUB_ITA.mp4', $page + 24));
        }

        $series = $this->onlySeries($this->check());

        self::assertSame(['library' => 'series', 'folder' => self::PART_1, 'offset' => 24, 'parts' => false, 'explained' => 2, 'missing' => 2], $series->relink['proposal']);
        self::assertSame(24, $this->recordOf($series, 13)['candidates'][0]['offset']);
    }

    public function testOldEpisodeNumbersOfTheRecordsAreStale(): void
    {
        $this->association(1, self::PART_1, 12);
        $this->completed(1, self::PART_1, 'Show_Ep_13_SUB_ITA.mp4', '1', originalFile: 'Show_Ep_01_SUB_ITA.mp4', episode: '1');

        $series = $this->onlySeries($this->check());

        self::assertSame(['records_stale'], $this->classes($series));
        self::assertSame(['kind' => 'records_stale', 'library' => 'series', 'folder' => self::PART_1, 'offset' => 12, 'parts' => false, 'create' => false, 'files_to_move' => 0, 'records' => 1], $series->association);
    }

    /**
     * One more file with the same scheme next to a moved part: two offsets explain as many files, so nothing is
     * proposed and both are listed.
     */
    public function testATieProposesNothingAndListsTheAlternatives(): void
    {
        foreach ([1, 2, 3] as $page) {
            $this->record($page, EpisodeDownloadState::completed, self::TEMP, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page), (string) $page, onDisk: false);
        }
        foreach ([13, 14, 15, 16] as $number) {
            $this->file(self::PART_1, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $number));
        }

        $series = $this->onlySeries($this->check());

        self::assertNull($series->relink['proposal']);
        self::assertSame([
            ['library' => 'series', 'folder' => self::PART_1, 'offset' => 12, 'parts' => false, 'explained' => 3],
            ['library' => 'series', 'folder' => self::PART_1, 'offset' => 13, 'parts' => false, 'explained' => 3],
        ], $series->relink['alternatives']);
        self::assertFalse($series->toArray()['records'][0]['candidates'][0]['proposed']);
    }

    public function testASingleMissingFileIsNeverProposed(): void
    {
        $this->record(1, EpisodeDownloadState::completed, self::TEMP, 'Show_Ep_01_SUB_ITA.mp4', '1', onDisk: false);
        $this->file(self::PART_1, 'Show_Ep_13_SUB_ITA.mp4');

        $series = $this->onlySeries($this->check());

        self::assertNull($series->relink['proposal']);
        self::assertSame([], $series->relink['alternatives']);
        self::assertFalse($series->toArray()['records'][0]['candidates'][0]['proposed']);
    }

    /**
     * An episode really deleted in the middle of a moved part does not hide the proposal for the others.
     */
    public function testADeletedEpisodeDoesNotHideTheProposal(): void
    {
        foreach ([1, 2, 3, 4] as $page) {
            $this->record($page, EpisodeDownloadState::completed, self::TEMP, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page), (string) $page, onDisk: false);
            if ($page !== 3) {
                $this->file(self::PART_1, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page + 12));
            }
        }

        $series = $this->onlySeries($this->check());

        self::assertSame(['library' => 'series', 'folder' => self::PART_1, 'offset' => 12, 'parts' => false, 'explained' => 3, 'missing' => 4], $series->relink['proposal']);
        $third = $this->recordOf($series, 3);
        self::assertSame(['file_missing'], array_column($third['issues'], 'class'));
    }

    /**
     * A candidate is exactly the name the reorganization would give: a renamed range, a different padding or a
     * different case are not.
     */
    public function testACandidateHasExactlyTheComputedName(): void
    {
        // Each download has its own name scheme, so that only the case under test can match
        $this->record(1, EpisodeDownloadState::completed, self::TEMP, 'Range_Ep_07-08_SUB_ITA.mp4', '7-8', onDisk: false);
        $this->file(self::PART_1, 'Range_Ep_19_SUB_ITA.mp4');
        $this->record(2, EpisodeDownloadState::completed, self::TEMP, 'Padding_Ep_09_SUB_ITA.mp4', '9', onDisk: false);
        $this->file(self::PART_1, 'Padding_Ep_021_SUB_ITA.mp4');
        $this->record(3, EpisodeDownloadState::completed, self::TEMP, 'Case_Ep_09_SUB_ITA.mp4', '9', onDisk: false);
        $this->file(self::PART_1, 'case_ep_21_sub_ita.mp4');

        $series = $this->onlySeries($this->check());

        self::assertNull($series->relink);
        self::assertSame(['file_missing'], $this->classes($series));
    }

    public function testSymbolicLinksHiddenNamesAndFilesStillDownloadingAreNotCandidates(): void
    {
        foreach ([1, 2, 3] as $page) {
            $this->record($page, EpisodeDownloadState::completed, self::TEMP, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page), (string) $page, onDisk: false);
        }
        $this->file(self::TEMP, 'target.bin');
        $this->fs->symlink($this->base . self::TEMP . '/target.bin', $this->base . self::PART_1 . '/Show_Ep_13_SUB_ITA.mp4');
        $this->file(self::PART_1, '.Show_Ep_14_SUB_ITA.mp4');
        $this->file(self::PART_1, 'Show_Ep_15_SUB_ITA.mp4');
        $this->file(self::PART_1, 'Show_Ep_15_SUB_ITA.mp4.part');

        $report = $this->check();

        self::assertNull($this->onlySeries($report)->relink);
        self::assertSame(0, $report->unownedVideos);
    }

    /**
     * The file names are compared byte for byte: a record whose name differs only in case does not own the file.
     */
    public function testRecordsOwnTheirFileByteForByte(): void
    {
        $this->record(1, EpisodeDownloadState::completed, self::TEMP, 'show_ep_01_SUB_ITA.mp4', '1', onDisk: false);
        $this->file(self::TEMP, 'Show_Ep_01_SUB_ITA.mp4');

        $report = $this->check();

        self::assertSame(1, $report->unownedVideos);
        self::assertSame('missing', $this->onlySeries($report)->toArray()['records'][0]['file_status']);
    }

    /**
     * B3: a failed download (its .part left in the temp folder) whose episode was placed by hand with the right name.
     * A completed download with only its .part is "partial".
     */
    #[TestWith([EpisodeDownloadState::error_downloading])]
    #[TestWith([EpisodeDownloadState::cancelled])]
    public function testAFailedDownloadPlacedByHandIsFoundAndAPartialDownloadIsReported(EpisodeDownloadState $state): void
    {
        foreach ([1, 2] as $page) {
            $this->record($page, EpisodeDownloadState::completed, self::TEMP, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page), (string) $page, onDisk: false);
            $this->file(self::PART_1, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page + 12));
        }
        $this->record(8, $state, self::TEMP, 'Show_Ep_08_SUB_ITA.mp4', '8', onDisk: false);
        $this->file(self::TEMP, 'Show_Ep_08_SUB_ITA.mp4.part');
        $this->file(self::PART_1, 'Show_Ep_20_SUB_ITA.mp4');
        $this->record(9, EpisodeDownloadState::completed, self::TEMP, 'Show_Ep_09_SUB_ITA.mp4', '9', onDisk: false);
        $this->file(self::TEMP, 'Show_Ep_09_SUB_ITA.mp4.part-Frag3');

        $series = $this->onlySeries($this->check());

        self::assertSame(['library' => 'series', 'folder' => self::PART_1, 'offset' => 12, 'parts' => false, 'explained' => 3, 'missing' => 3], $series->relink['proposal']);
        $failed = $this->recordOf($series, 8);
        self::assertSame('partial', $failed['file_status']);
        self::assertSame('moved', $failed['issues'][0]['class']);
        self::assertTrue($failed['candidates'][0]['proposed']);
        self::assertSame(['partial'], array_column($this->recordOf($series, 9)['issues'], 'class'));
    }

    public function testMissingFilesAndFoldersOfCompletedDownloads(): void
    {
        $this->record(1, EpisodeDownloadState::completed, self::TEMP, 'Show_Ep_01_SUB_ITA.mp4', '1', onDisk: false);
        $this->record(2, EpisodeDownloadState::completed, '/Gone/Stagione 1', 'Show_Ep_02_SUB_ITA.mp4', '2', onDisk: false);
        // A retry that failed after a completed download: its file is still expected
        $this->record(3, EpisodeDownloadState::error_downloading, self::TEMP, 'Show_Ep_03_SUB_ITA.mp4', '3', onDisk: false, hasCompletedAttempt: true);
        // Never completed: no file is expected
        $this->record(4, EpisodeDownloadState::created, self::TEMP, 'Show_Ep_04_SUB_ITA.mp4', '4', onDisk: false);

        $series = $this->onlySeries($this->check());

        self::assertSame(['file_missing'], array_column($this->recordOf($series, 1)['issues'], 'class'));
        self::assertSame(['folder_missing'], array_column($this->recordOf($series, 2)['issues'], 'class'));
        self::assertSame(['file_missing'], array_column($this->recordOf($series, 3)['issues'], 'class'));
        self::assertNull($this->recordOf($series, 4));
    }

    public function testTwoRecordsOnOneFileAreDuplicates(): void
    {
        $this->completed(1, self::TEMP, 'Show_Ep_01_SUB_ITA.mp4', '1');
        $this->records[] = $this->makeRecord(2, EpisodeDownloadState::completed, self::TEMP, 'Show_Ep_01_SUB_ITA.mp4', '1');

        $series = $this->onlySeries($this->check());

        self::assertSame([2], $this->recordOf($series, 1)['duplicate_of']);
        self::assertSame([1], $this->recordOf($series, 2)['duplicate_of']);
    }

    /**
     * A file with no record where the reorganization would put a download that cannot take it (being downloaded):
     * the season folder drawer would refuse.
     */
    public function testAFileWhereTheReorganizationWouldPutADownloadIsBlocking(): void
    {
        $this->association(1, self::PART_1, 12);
        $this->record(1, EpisodeDownloadState::downloading, self::TEMP, 'Show_Ep_01_SUB_ITA.mp4', '1', onDisk: false);
        $this->file(self::PART_1, 'Show_Ep_13_SUB_ITA.mp4');

        $series = $this->onlySeries($this->check());

        self::assertSame(['blocking_file'], $this->classes($series));
        self::assertSame(['library' => 'series', 'folder' => self::PART_1, 'file' => 'Show_Ep_13_SUB_ITA.mp4', 'association' => 'current'], $this->recordOf($series, 1)['blocking']);
    }

    public function testVideoFilesWithNoRecordInTheSeasonFolderAreNoted(): void
    {
        $this->association(1, self::PART_1, 0);
        $this->completed(1, self::PART_1, 'Show_Ep_01_SUB_ITA.mp4', '1');
        $this->file(self::PART_1, 'Extra_Special.mkv');
        $this->file(self::PART_1, 'notes.txt');

        $report = $this->check();
        $series = $this->onlySeries($report);

        self::assertFalse($report->hasIssues());
        self::assertSame(['type' => 'unowned_files', 'library' => 'series', 'folder' => self::PART_1, 'count' => 1, 'names' => ['Extra_Special.mkv']], $series->notes[0]);
    }

    public function testSeriesAreGroupedByTriggerTrackerOrAnimePageAndCanBeFiltered(): void
    {
        $this->record(1, EpisodeDownloadState::completed, self::TEMP, 'Show_Ep_01_SUB_ITA.mp4', '1', onDisk: false);
        $this->record(2, EpisodeDownloadState::completed, self::TEMP, 'Other_Ep_01_SUB_ITA.mp4', '1', onDisk: false, trackerId: 99);
        $this->records[] = new LibraryRecord(3, EpisodeDownloadState::completed, 'animeworld', 'https://www.animeworld.ac/play/no-tracker.ab12/xyz', self::TEMP, 'NoTracker_Ep_01_SUB_ITA.mp4', '1', '1', 'NoTracker_Ep_01_SUB_ITA.mp4', true);

        $report = $this->check();

        // Sorted by title
        self::assertSame(['https://www.animeworld.ac/play/no-tracker.ab12', 'MyAnimeList #99 (not in list)', 'Show part 2'], array_map(static fn(LibraryCheckSeries $series): string => $series->title, $report->series));
        self::assertSame('animeworld', $report->series[0]->provider);
        self::assertNull($report->series[0]->tracker);
        self::assertFalse($report->series[1]->inList);
        self::assertTrue($report->series[2]->inList);

        $filtered = $this->check('myanimelist', 99);
        self::assertSame(['myanimelist:99'], array_map(static fn(LibraryCheckSeries $series): string => $series->key, $filtered->series));
        self::assertSame(1, $filtered->downloads);
    }

    public function testDownloadsMarkedAsRemovedAreReportedApart(): void
    {
        $this->records[] = $this->makeRecord(1, EpisodeDownloadState::completed, self::TEMP, 'Show_Ep_01_SUB_ITA.mp4', '1', removedAt: new \DateTimeImmutable('2026-12-01'));
        $this->records[] = $this->makeRecord(2, EpisodeDownloadState::completed, self::TEMP, 'Show_Ep_02_SUB_ITA.mp4', '2', removedAt: new \DateTimeImmutable('2026-12-01'));
        $this->file(self::TEMP, 'Show_Ep_02_SUB_ITA.mp4');
        // A file that could be the removed episode 1 is not proposed: it is gone on purpose
        $this->file(self::PART_1, 'Show_Ep_13_SUB_ITA.mp4');

        $report = $this->check();
        $series = $this->onlySeries($report);

        self::assertSame(['removed'], $this->classes($series));
        self::assertFalse($report->hasIssues(), 'a removed mark is not a problem');
        self::assertNull($series->relink);
        self::assertStringContainsString('gone on purpose', $this->recordOf($series, 1)['issues'][0]['message']);
        self::assertStringContainsString('its file is back on disk', $this->recordOf($series, 2)['issues'][0]['message']);
        self::assertSame('2026-12-01T00:00:00+00:00', substr($this->recordOf($series, 1)['removed_at'], 0, 19) . '+00:00');
    }

    /**
     * Part 2 moved into part 1's folder: its files are candidates of part 2, not "files with no record" of part 1.
     */
    public function testTheUnownedNoteLeavesOutTheCandidatesOfAnotherSeries(): void
    {
        $this->association(2, self::PART_1, 0);
        $this->completed(1, self::PART_1, 'Show_Ep_01_SUB_ITA.mp4', '1', trackerId: 2);
        foreach ([1, 2] as $page) {
            $this->record(10 + $page, EpisodeDownloadState::completed, self::TEMP, sprintf('Show2_Ep_%02d_SUB_ITA.mp4', $page), (string) $page, onDisk: false);
            $this->file(self::PART_1, sprintf('Show2_Ep_%02d_SUB_ITA.mp4', $page + 12));
        }
        $this->file(self::PART_1, 'Extra.mkv');

        $report = $this->check();
        $part1 = array_find($report->series, static fn(LibraryCheckSeries $series) => $series->key === 'myanimelist:2');

        self::assertSame(['type' => 'unowned_files', 'library' => 'series', 'folder' => self::PART_1, 'count' => 1, 'names' => ['Extra.mkv']], $part1->notes[0]);
    }

    public function testTheFileStatusOfOneDownload(): void
    {
        $scanner = new LibraryScanner(new LibraryRoots($this->base), self::TEMP);
        $this->file(self::TEMP, 'A.mp4');
        $this->file(self::TEMP, '.redownload-5-B.mp4.part-Frag1');

        $entries = $scanner->listFolder(Library::series, self::TEMP);

        self::assertSame(LibraryFileStatus::present, $scanner->fileStatus($entries, 1, 'A.mp4'));
        self::assertSame(LibraryFileStatus::partial, $scanner->fileStatus($entries, 5, 'B.mp4'));
        self::assertSame(LibraryFileStatus::missing, $scanner->fileStatus($entries, 6, 'B.mp4'));
        self::assertSame(LibraryFileStatus::missing, $scanner->fileStatus($scanner->listFolder(Library::series, '/Nope'), 1, 'A.mp4'));
    }

    private function check(?string $tracker = null, ?int $trackerId = null): LibraryCheckReport
    {
        $downloads = $this->createStub(EpisodeDownloadRepository::class);
        $downloads->method('findLibraryRecords')->willReturn($this->records);
        $seasons = $this->createStub(SeasonFolderRepository::class);
        $seasons->method('findAll')->willReturn($this->seasons);
        $lists = $this->createStub(ListAnimeRepository::class);
        $lists->method('findTitles')->willReturn($this->titles);
        $operations = $this->createStub(SeasonFolderOperationRepository::class);
        $operations->method('findPending')->willReturn($this->pending);

        $roots = new LibraryRoots($this->base, $this->withFilms ? $this->films : null);
        $checker = new AnimeLibraryChecker($downloads, $seasons, $lists, $operations, new LibraryScanner($roots, self::TEMP), new EpisodeNumberCalculator());

        return $checker->check($tracker, $trackerId);
    }

    private function onlySeries(LibraryCheckReport $report): LibraryCheckSeries
    {
        self::assertSame(LibraryCheckStatus::ok, $report->status);
        self::assertCount(1, $report->series);

        return $report->series[0];
    }

    /**
     * @return list<string>
     */
    private function classes(LibraryCheckSeries $series): array
    {
        return $series->toArray()['classes'];
    }

    private function recordOf(LibraryCheckSeries $series, int $id): ?array
    {
        foreach ($series->toArray()['records'] as $record) {
            if ($record['id'] === $id) {
                return $record;
            }
        }

        return null;
    }

    private function association(int $trackerId, string $folder, int $offset): void
    {
        $this->seasons[] = new SeasonFolder()->setId($trackerId)->setTracker('myanimelist')->setFolder($folder)->setEpisodeOffset($offset);
    }

    /**
     * A completed download whose file is on disk.
     */
    private function completed(int $id, string $folder, string $file, string $page, ?string $originalFile = null, ?string $episode = null, int $trackerId = 1): void
    {
        $this->record($id, EpisodeDownloadState::completed, $folder, $file, $page, originalFile: $originalFile, episode: $episode, trackerId: $trackerId);
    }

    private function record(int $id, EpisodeDownloadState $state, string $folder, string $file, string $page, bool $onDisk = true, ?string $originalFile = null, ?string $episode = null, int $trackerId = 1, ?bool $hasCompletedAttempt = null): void
    {
        $this->records[] = $this->makeRecord($id, $state, $folder, $file, $page, $originalFile, $episode, $trackerId, $hasCompletedAttempt);
        if ($onDisk) {
            $this->file($folder, $file);
        }
    }

    private function makeRecord(int $id, EpisodeDownloadState $state, string $folder, string $file, string $page, ?string $originalFile = null, ?string $episode = null, int $trackerId = 1, ?bool $hasCompletedAttempt = null, ?\DateTimeImmutable $removedAt = null, Library $library = Library::series): LibraryRecord
    {
        return new LibraryRecord(
            $id, $state, 'animeworld', 'https://www.animeworld.ac/play/show.ab12/' . $id,
            $folder, $file, $episode ?? $page, $page, $originalFile ?? $file,
            $hasCompletedAttempt ?? $state === EpisodeDownloadState::completed,
            'myanimelist', $trackerId, $removedAt, $library,
        );
    }

    private function file(string $folder, string $name): void
    {
        $this->fs->dumpFile($this->base . $folder . '/' . $name, 'x');
    }
}
