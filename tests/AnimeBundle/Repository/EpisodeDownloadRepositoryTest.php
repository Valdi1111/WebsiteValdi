<?php

namespace App\Tests\AnimeBundle\Repository;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The download summary queries of the detail views as Doctrine reads them, without a database: the trigger tracker
 * only for a season folder, any tracker row for an anime, counts per state and the latest downloads first.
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

    private function assertCompiles(string $dql): void
    {
        $compiled = $this->compileDql($dql);

        $this->assertStringContainsString('episode_download_tracker', $compiled['sql']);
        foreach (self::DEPRECATIONS as $link) {
            $this->assertArrayNotHasKey($link, $compiled['deprecations']);
        }
    }
}
