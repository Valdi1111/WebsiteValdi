<?php

namespace App\Tests\AnimeBundle\Command;

use App\AnimeBundle\Command\AnimeAddDownloadCommand;
use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Exception\CacheAnimeNotFoundException;
use App\AnimeBundle\Exception\UnsupportedWebsiteException;
use App\AnimeBundle\Model\EpisodeDownloadOutcome;
use App\AnimeBundle\Model\EpisodeDownloadRequest;
use App\AnimeBundle\Model\EpisodeDownloadResult;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\TrackerIdentifier;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class AnimeAddDownloadCommandTest extends TestCase
{
    private ?EpisodeDownloadRequest $request = null;

    public function testShowsEachEpisodeWithItsResult(): void
    {
        $queued = new EpisodeDownload()->setOriginalEpisode('3')->setEpisode('15')->setFolder('/Kusuriya/Stagione 3')
            ->setFile('KusuriyaNoHitorigoto3_Ep_15_SUB_ITA.mp4')->setState(EpisodeDownloadState::created);
        $refused = new EpisodeDownload()->setOriginalEpisode('4')->setEpisode('4')->setState(EpisodeDownloadState::rejected_provider);
        $tester = $this->tester([
            new EpisodeDownloadResult(EpisodeDownloadOutcome::created, $queued),
            new EpisodeDownloadResult(EpisodeDownloadOutcome::rejected_provider, $refused, 'The series follows animeunity.'),
        ]);

        $tester->execute(['url' => 'https://www.animeworld.ac/play/show.abc/x', '--all' => true]);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertStringContainsString('3 → 15', $display);
        self::assertStringContainsString('KusuriyaNoHitorigoto3_Ep_15_SUB_ITA.mp4', $display);
        self::assertStringContainsString('Refused (other provider)', $display);
        self::assertStringContainsString('The series follows animeunity.', $display);
        self::assertStringContainsString('2 episode(s): 1 Queued, 1 Refused (other provider). 1 queued for the workers.', $display);
        self::assertTrue($this->request->isAll());
        self::assertTrue($this->request->isSave());
        self::assertTrue($this->request->isFilter());
        // The list statuses of the Settings page only choose the automatic downloads, and a cancelled or deleted episode is
        // queued again
        self::assertTrue($this->request->isManual());
    }

    public function testDryRunSavesNothing(): void
    {
        $tester = $this->tester([new EpisodeDownloadResult(EpisodeDownloadOutcome::created, new EpisodeDownload()->setOriginalEpisode('1')->setEpisode('1'))]);

        $tester->execute(['url' => 'https://www.animeworld.ac/play/show.abc/x', '--dry-run' => true, '--no-filter' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertFalse($this->request->isSave());
        self::assertFalse($this->request->isFilter());
        self::assertStringContainsString('Dry run: nothing was saved', $tester->getDisplay());
    }

    public function testUnsupportedUrl(): void
    {
        $tester = $this->tester(new UnsupportedWebsiteException());

        self::assertSame(Command::INVALID, $tester->execute(['url' => 'https://example.com/x']));
        self::assertStringContainsString('No provider handles https://example.com/x', $tester->getDisplay());
    }

    public function testAnimeNotInTheListSuggestsNoFilter(): void
    {
        $tester = $this->tester(new CacheAnimeNotFoundException([TrackerIdentifier::fromMyAnimeList(1)]));

        self::assertSame(Command::FAILURE, $tester->execute(['url' => 'https://www.animeworld.ac/play/show.abc/x']));
        self::assertStringContainsString('--no-filter', $tester->getDisplay());
    }

    /**
     * @param list<EpisodeDownloadResult>|\Throwable $answer
     */
    private function tester(array|\Throwable $answer): CommandTester
    {
        $manager = $this->createStub(EpisodeDownloadManager::class);
        $manager->method('processDownloadRequest')->willReturnCallback(function (EpisodeDownloadRequest $request) use ($answer): array {
            $this->request = $request;
            if ($answer instanceof \Throwable) {
                throw $answer;
            }
            return $answer;
        });

        return new CommandTester(new AnimeAddDownloadCommand($manager));
    }
}
