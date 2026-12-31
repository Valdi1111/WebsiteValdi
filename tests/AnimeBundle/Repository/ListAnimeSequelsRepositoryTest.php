<?php

namespace App\Tests\AnimeBundle\Repository;

use App\AnimeBundle\Entity\ListAnimeSequels;
use App\AnimeBundle\Model\ListAnimeStatus;
use App\AnimeBundle\Repository\ListAnimeSequelsRepository;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The queries on the sequels as Doctrine reads them, without a database.
 */
class ListAnimeSequelsRepositoryTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    /** The user knows them: a sequel can be of interest */
    private const array KNOWN = [ListAnimeStatus::completed, ListAnimeStatus::watching];

    private ListAnimeSequelsRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new ListAnimeSequelsRepository($this->recordingRegistry(ListAnimeSequels::class));
    }

    public function testTheAnimeNeverReadComeFirst(): void
    {
        $this->repository->findNextToRead('anilist', 160);

        // MySQL sorts null, the ones without a row, before every date
        $sql = $this->compiled();
        self::assertMatchesRegularExpression('/FROM anime_list (\w+) LEFT JOIN anime_list_sequels (\w+) ON .* WHERE .*\1\.status IN \(\?\) ORDER BY \2\.checked_at ASC/', $sql);
        self::assertSame([['tracker' => 'anilist', 'statuses' => self::KNOWN]], $this->recordedParameters);
        self::assertSame([160], $this->recordedMaxResults);
    }

    public function testOnlyTheAnimeThatWereReadHaveSequels(): void
    {
        $this->repository->findRead('anilist');

        self::assertMatchesRegularExpression('/FROM anime_list_sequels (\w+) INNER JOIN anime_list (\w+) ON .* WHERE .*\1\.sequels IS NOT NULL AND \2\.status IN \(\?\)/', $this->compiled());
        self::assertSame([['tracker' => 'anilist', 'statuses' => self::KNOWN]], $this->recordedParameters);
    }

    /**
     * MySQL refuses to compare two texts of tables with different collations, and the collation of a table depends on when
     * it was created.
     */
    public function testTheTrackersOfTheTwoTablesAreNotComparedWithEachOther(): void
    {
        $this->repository->findNextToRead('anilist', 160);
        $this->repository->findRead('anilist');

        foreach ($this->recordedDql as $dql) {
            self::assertDoesNotMatchRegularExpression('/\w+\.tracker = \w+\.tracker/', $dql);
        }
    }

    private function compiled(): string
    {
        self::assertCount(1, $this->recordedDql);

        return $this->compileDql($this->recordedDql[0])['sql'];
    }
}
