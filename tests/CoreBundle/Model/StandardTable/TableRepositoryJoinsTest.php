<?php

namespace App\Tests\CoreBundle\Model\StandardTable;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\EpisodeDownloadTracker;
use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\SeasonFolder;
use App\CoreBundle\Model\StandardTable\TableConfiguration;
use App\CoreBundle\Model\StandardTable\TableJoin;
use App\CoreBundle\Model\StandardTable\TableRepositoryTrait;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The joins of a StandardTable configuration as Doctrine reads them: the DQL they add compiles with the real
 * mappings (no database), and a class join no longer triggers the WITH deprecation (doctrine/orm#12192).
 */
class TableRepositoryJoinsTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    private const WITH_ON_CLASS_JOIN = 'https://github.com/doctrine/orm/issues/12192';

    /**
     * @param class-string $rootEntityClass
     */
    private function dqlWithJoins(string $rootEntityClass, TableConfiguration $config): string
    {
        $qb = (new QueryBuilder($this->createStub(EntityManagerInterface::class)))
            ->select('e')
            ->from($rootEntityClass, 'e');

        $repository = new class {
            use TableRepositoryTrait {
                applyConfiguredJoins as public;
            }
        };
        $repository->applyConfiguredJoins($qb, $config);

        return $qb->getDQL();
    }

    public function testTheSeasonFoldersTableJoinsTheListWithOn(): void
    {
        // As in the anime season folders table
        $dql = $this->dqlWithJoins(SeasonFolder::class, new TableConfiguration(
            rootEntityClass: SeasonFolder::class,
            joins: [TableJoin::left(join: ListAnime::class, alias: 'a', condition: 'a.id = e.id AND a.tracker = e.tracker')],
        ));

        $this->assertStringContainsString('LEFT JOIN '.ListAnime::class.' a ON a.id = e.id AND a.tracker = e.tracker', $dql);

        $compiled = $this->compileDql($dql);
        $this->assertStringContainsString('LEFT JOIN anime_list', $compiled['sql']);
        $this->assertArrayNotHasKey(self::WITH_ON_CLASS_JOIN, $compiled['deprecations']);
    }

    public function testTheDownloadsTableMixesAssociationAndClassJoins(): void
    {
        // As in the anime downloads table, plus an association join with a condition
        $dql = $this->dqlWithJoins(EpisodeDownload::class, new TableConfiguration(
            rootEntityClass: EpisodeDownload::class,
            joins: [
                'a' => 'e.attempts',
                TableJoin::left('e.trackers', 't', 't.isTrigger = true'),
                TableJoin::left(join: EpisodeDownloadTracker::class, alias: 'dt', condition: 'dt.episodeDownload = e AND dt.isTrigger = true'),
            ],
        ));

        $this->assertStringContainsString('LEFT JOIN e.attempts a', $dql);
        $this->assertStringContainsString('LEFT JOIN e.trackers t WITH t.isTrigger = true', $dql);
        $this->assertStringContainsString('LEFT JOIN '.EpisodeDownloadTracker::class.' dt ON dt.episodeDownload = e AND dt.isTrigger = true', $dql);

        $compiled = $this->compileDql($dql);
        $this->assertStringContainsString('LEFT JOIN anime_episode_download_tracker', $compiled['sql']);
        $this->assertArrayNotHasKey(self::WITH_ON_CLASS_JOIN, $compiled['deprecations']);
    }
}
