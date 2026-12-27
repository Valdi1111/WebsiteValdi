<?php

namespace App\Tests\AnimeBundle\Repository;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The queries of the detail views and of the missing episodes as Doctrine reads them, without a database: the trigger
 * tracker only for a season folder, any tracker row for an anime, counts per state and the latest downloads first; one
 * query for the records of a folder or of every season folder.
 */
class EpisodeDownloadRepositoryTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    private const DEPRECATIONS = [
        'https://github.com/doctrine/orm/issues/12192', // WITH on a class join
        'https://github.com/doctrine/orm/issues/11313', // string sort direction
    ];

    private function repository(): EpisodeDownloadRepository
    {
        return new EpisodeDownloadRepository($this->recordingRegistry(EpisodeDownload::class));
    }

    public function testTheCountsOfASeasonFolderOnlyTakeTheTriggerTracker(): void
    {
        $this->repository()->countSeriesDownloadsByState('myanimelist', 52991, true);

        $this->assertCount(1, $this->recordedDql);
        $dql = $this->recordedDql[0];
        $this->assertStringContainsString('COUNT(DISTINCT e.id)', $dql);
        $this->assertStringContainsString('INNER JOIN e.trackers t WITH t.isTrigger = true', $dql);
        $this->assertStringContainsString('GROUP BY e.state', $dql);
        $this->assertCompiles($dql);
    }

    public function testTheCountsOfAnAnimeTakeAnyTrackerRow(): void
    {
        $this->repository()->countSeriesDownloadsByState('anilist', 154587, false);

        $dql = $this->recordedDql[0];
        $this->assertStringContainsString('INNER JOIN e.trackers t WHERE', $dql);
        $this->assertStringNotContainsString('isTrigger', $dql);
        $this->assertCompiles($dql);
    }

    public function testTheRecentDownloadsAreTheLatestOnes(): void
    {
        $this->assertSame([], $this->repository()->findRecentSeriesDownloads('myanimelist', 52991, true, 50));

        $dql = $this->recordedDql[0];
        $this->assertStringStartsWith('SELECT DISTINCT e.id, e.provider, e.episode, e.state, e.folder, e.file, e.created, e.completed, e.removedAt AS removed_at', $dql);
        $this->assertStringEndsWith('ORDER BY e.id DESC', $dql);
        $this->assertCompiles($dql);
    }

    public function testNoCountsGiveAnEmptyMap(): void
    {
        $this->assertSame([], $this->repository()->countSeriesDownloadsByState('myanimelist', 1, false));
    }

    public function testTheRecordsOfEverySeasonFolderAreOneQuery(): void
    {
        $this->assertSame([], $this->repository()->findSeasonFolderRecords('myanimelist'));

        $this->assertCount(1, $this->recordedDql);
        $dql = $this->recordedDql[0];
        $this->assertStringContainsString('s.tracker = :tracker AND s.library = e.library AND s.folder = e.folder', $dql);
        $this->assertStringContainsString('completedAttempts', $dql);
        $this->assertCompiles($dql);
    }

    public function testTheRecordsOfOneFolderAreOneQuery(): void
    {
        $this->assertSame([], $this->repository()->findFolderRecords(Library::series, '/Show/Stagione 1'));

        $this->assertCount(1, $this->recordedDql);
        $this->assertStringContainsString('WHERE e.library = :library AND e.folder = :folder', $this->recordedDql[0]);
        $this->assertCompiles($this->recordedDql[0]);
    }

    public function testTheLibraryCheckStillReadsEveryRecord(): void
    {
        $this->repository()->findLibraryRecords();

        $this->assertStringNotContainsString('e.folder =', $this->recordedDql[0]);
        $this->assertCompiles($this->recordedDql[0]);
    }

    public function testTheLatestAcceptedDownloadIsNeverARefusedOne(): void
    {
        $this->assertNull($this->repository()->findLatestAccepted('myanimelist', 52991));

        $dql = $this->recordedDql[0];
        $this->assertStringContainsString('t.isTrigger = true', $dql);
        $this->assertStringContainsString('e.state NOT IN (:rejected)', $dql);
        $this->assertStringEndsWith('ORDER BY acceptanceTime DESC, e.id DESC', $dql);
        $this->assertCompiles($dql);
    }

    public function testTheLatestAcceptedDownloadOfAnyTracker(): void
    {
        $this->repository()->findLatestAccepted('anilist', 154587, false);

        $this->assertStringNotContainsString('isTrigger', $this->recordedDql[0]);
        $this->assertCompiles($this->recordedDql[0]);
    }

    public function testTheDownloadsOfEveryAnimeAreOneQueryWhateverTheTrigger(): void
    {
        $this->assertSame([], $this->repository()->findIdsByAnime('anilist'));
        $this->repository()->findIdsByAnime('anilist', 154587);
        $this->assertSame([], $this->repository()->findRecords([1, 2]));

        $this->assertCount(3, $this->recordedDql);
        $this->assertStringNotContainsString('isTrigger', $this->recordedDql[0]);
        $this->assertStringEndsWith('WHERE t.tracker = :tracker', $this->recordedDql[0]);
        $this->assertStringContainsString('t.trackerId = :trackerId', $this->recordedDql[1]);
        $this->assertStringContainsString('e.id IN (:ids)', $this->recordedDql[2]);
        array_map($this->assertCompiles(...), $this->recordedDql);
    }

    private function assertCompiles(string $dql): void
    {
        $compiled = $this->compileDql($dql);

        $this->assertStringContainsString('anime_episode_download_tracker', $compiled['sql']);
        foreach (self::DEPRECATIONS as $link) {
            $this->assertArrayNotHasKey($link, $compiled['deprecations']);
        }
    }
}
