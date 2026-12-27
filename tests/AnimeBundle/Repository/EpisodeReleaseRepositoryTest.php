<?php

namespace App\Tests\AnimeBundle\Repository;

use App\AnimeBundle\Entity\EpisodeRelease;
use App\AnimeBundle\Model\TrackerIdentifier;
use App\AnimeBundle\Repository\EpisodeReleaseRepository;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The deleted episodes of an anime page and of a series as Doctrine reads the query, without a database.
 */
class EpisodeReleaseRepositoryTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    public function testOnlyTheDeletedEpisodesOfThePageAreRead(): void
    {
        $repository = new EpisodeReleaseRepository($this->recordingRegistry(EpisodeRelease::class));

        $this->assertSame([], $repository->findDeletedEpisodes('animeworld', '/play/show.abc'));

        $dql = $this->recordedDql[0];
        $this->assertStringContainsString('r.deletedEpisode IS NOT NULL AND r.episodeUrl LIKE :pages', $dql);
        $this->assertStringContainsString('FROM anime_episode_release', $this->compileDql($dql)['sql']);
    }

    public function testTheDeletedEpisodesOfASeriesAreTheOnesOfTheOtherProviders(): void
    {
        $repository = new EpisodeReleaseRepository($this->recordingRegistry(EpisodeRelease::class));

        $this->assertSame([], $repository->findDeletedWithOtherProviders('animeworld', TrackerIdentifier::fromMyAnimeList(1)));

        $dql = $this->recordedDql[0];
        $this->assertStringContainsString('r.provider != :provider AND r.deletedTracker = :tracker AND r.deletedTrackerId = :trackerId', $dql);
        $this->assertStringContainsString('FROM anime_episode_release', $this->compileDql($dql)['sql']);
    }
}
