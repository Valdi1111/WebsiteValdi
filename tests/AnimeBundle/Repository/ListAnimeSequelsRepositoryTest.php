<?php

namespace App\Tests\AnimeBundle\Repository;

use App\AnimeBundle\Entity\ListAnimeSequels;
use App\AnimeBundle\Repository\ListAnimeSequelsRepository;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The queries on the sequels as Doctrine reads them, without a database.
 */
class ListAnimeSequelsRepositoryTest extends KernelTestCase
{
    use RepositoryDqlTrait;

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
    }

    public function testOnlyTheAnimeThatWereReadHaveSequels(): void
    {
        $this->repository->findRead('anilist');

        self::assertMatchesRegularExpression('/FROM anime_list_sequels (\w+) INNER JOIN anime_list (\w+) ON .* WHERE .*\1\.sequels IS NOT NULL AND \2\.status IN \(\?\)/', $this->compiled());
    }

    private function compiled(): string
    {
        self::assertCount(1, $this->recordedDql);

        return $this->compileDql($this->recordedDql[0])['sql'];
    }
}
