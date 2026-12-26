<?php

namespace App\Tests\AnimeBundle\Repository;

use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The list search query as Doctrine reads it, without a database: the season folder is joined with ON
 * (doctrine/orm#12192), results are sorted by title, and a numeric query puts the anime with that id first.
 */
class ListAnimeRepositoryTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    private const DEPRECATIONS = [
        'https://github.com/doctrine/orm/issues/12192', // WITH on a class join
        'https://github.com/doctrine/orm/issues/11313', // string sort direction
    ];

    private function search(string $query): string
    {
        (new ListAnimeRepository($this->recordingRegistry(ListAnime::class)))->search('anilist', $query);
        $this->assertCount(1, $this->recordedDql);

        return $this->recordedDql[0];
    }

    public function testATextSearchJoinsTheSeasonFolderWithOnAndSortsByTitle(): void
    {
        $dql = $this->search('frieren');

        $this->assertStringContainsString('LEFT JOIN '.SeasonFolder::class.' s ON s.id = a.id AND s.tracker = a.tracker', $dql);
        $this->assertStringEndsWith('ORDER BY a.title ASC', $dql);
        $this->assertCompilesWithoutDeprecations($dql);
    }

    public function testANumericSearchPutsTheExactIdFirst(): void
    {
        $dql = $this->search('154587');

        $this->assertStringContainsString('a.id = :id', $dql);
        $this->assertStringEndsWith('ORDER BY exactId ASC, a.title ASC', $dql);
        $this->assertCompilesWithoutDeprecations($dql);
    }

    private function assertCompilesWithoutDeprecations(string $dql): void
    {
        $compiled = $this->compileDql($dql);

        $this->assertStringContainsString('LEFT JOIN anime_season_folder', $compiled['sql']);
        foreach (self::DEPRECATIONS as $link) {
            $this->assertArrayNotHasKey($link, $compiled['deprecations']);
        }
    }
}
