<?php

namespace App\Tests\AnimeBundle\Command;

use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Command\AnimeLibraryCheckCommand;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\LibraryRecord;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SeasonFolderOperationRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\Library\AnimeLibraryChecker;
use App\AnimeBundle\Service\Library\LibraryScanner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

class AnimeLibraryCheckCommandTest extends TestCase
{
    private string $base;
    private Filesystem $fs;
    /** @var list<LibraryRecord> */
    private array $records = [];

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->base = sys_get_temp_dir() . '/anime-library-check-command-' . bin2hex(random_bytes(4));
        $this->fs->mkdir([$this->base . '/0000-temp', $this->base . '/Show/Stagione 1']);
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->base);
    }

    public function testShowsTheSeriesTheProposalAndTheCounts(): void
    {
        foreach ([1, 2] as $page) {
            $this->records[] = $this->record($page, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $page));
            $this->fs->dumpFile(sprintf('%s/Show/Stagione 1/Show_Ep_%02d_SUB_ITA.mp4', $this->base, $page + 12), 'x');
        }
        $tester = $this->tester();

        $tester->execute([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        $display = $tester->getDisplay();
        self::assertStringContainsString('Show [myanimelist:1]', $display);
        self::assertStringContainsString('2 of 2 missing files are in /Show/Stagione 1 with offset 12', $display);
        self::assertStringContainsString('Show_Ep_13_SUB_ITA.mp4 (offset 12) *', $display);
        self::assertStringContainsString('Nothing was changed.', $display);
    }

    public function testDownloadsMarkedAsRemovedAreNoProblem(): void
    {
        $this->records[] = $this->record(1, 'Show_Ep_01_SUB_ITA.mp4', new \DateTimeImmutable('2026-12-01'));
        $tester = $this->tester();

        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/removed +1/', $tester->getDisplay());
        self::assertStringContainsString('Everything is aligned', $tester->getDisplay());
        self::assertStringNotContainsString('with problems', $tester->getDisplay());
    }

    public function testJsonAndExitCodes(): void
    {
        $this->records[] = $this->record(1, 'Show_Ep_01_SUB_ITA.mp4');
        $this->fs->dumpFile($this->base . '/0000-temp/Show_Ep_01_SUB_ITA.mp4', 'x');
        $tester = $this->tester();

        $tester->execute(['--json' => true]);

        $tester->assertCommandIsSuccessful();
        $report = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ok', $report['status']);
        self::assertSame([], $report['series']);

        $this->fs->remove($this->base . '/0000-temp');
        $tester->execute([]);
        self::assertSame(AnimeLibraryCheckCommand::NOT_CHECKED, $tester->getStatusCode());
        self::assertStringContainsString('The temp folder /0000-temp does not exist', $tester->getDisplay());

        $tester->execute(['--anime' => '5']);
        self::assertSame(Command::INVALID, $tester->getStatusCode());
    }

    public function testAFilterThatMatchesNothingIsSaid(): void
    {
        $this->records[] = $this->record(1, 'Show_Ep_01_SUB_ITA.mp4');
        $tester = $this->tester();

        $tester->execute(['--tracker' => 'myanimelsit']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('No download matches --tracker=myanimelsit', $tester->getDisplay());
    }

    private function record(int $page, string $file, ?\DateTimeImmutable $removedAt = null): LibraryRecord
    {
        return new LibraryRecord($page, EpisodeDownloadState::completed, 'animeworld', 'https://www.animeworld.ac/play/show.ab12/' . $page,
            '/0000-temp', $file, (string) $page, (string) $page, $file, true, 'myanimelist', 1, $removedAt);
    }

    private function tester(): CommandTester
    {
        $downloads = $this->createStub(EpisodeDownloadRepository::class);
        $downloads->method('findLibraryRecords')->willReturnCallback(fn(): array => $this->records);
        $seasons = $this->createStub(SeasonFolderRepository::class);
        $seasons->method('findAll')->willReturn([]);
        $lists = $this->createStub(ListAnimeRepository::class);
        $lists->method('findTitles')->willReturn(['myanimelist:1' => 'Show']);
        $operations = $this->createStub(SeasonFolderOperationRepository::class);
        $operations->method('findPending')->willReturn(null);

        $checker = new AnimeLibraryChecker($downloads, $seasons, $lists, $operations, new LibraryScanner(new LibraryRoots($this->base), '/0000-temp'), new EpisodeNumberCalculator());

        return new CommandTester(new AnimeLibraryCheckCommand($checker));
    }
}
