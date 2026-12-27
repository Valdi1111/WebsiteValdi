<?php

namespace App\Tests\MangaBundle\Repository;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\ListLink;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\Api\SeriesListQuery;
use App\MangaBundle\Model\SeriesListSort;
use App\MangaBundle\Repository\LibraryRepository;
use App\MangaBundle\Repository\ListLinkRepository;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\SeriesRepository;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The queries of the manga compile against the mapping, without a database and without Doctrine deprecations.
 */
class MangaRepositoriesTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    /**
     * @return iterable<string, array{SeriesListQuery}>
     */
    public static function queries(): iterable
    {
        foreach (SeriesListSort::cases() as $sort) {
            yield $sort->value => [new SeriesListQuery(q: 'heart 100%', sort: $sort)];
            yield $sort->value . ', the other way' => [new SeriesListQuery(sort: $sort, order: $sort->defaultDirection() === \SortDirection::Ascending ? 'desc' : 'asc')];
        }
    }

    #[DataProvider('queries')]
    public function testSearch(SeriesListQuery $query): void
    {
        new SeriesRepository($this->recordingRegistry(Series::class))->search(MangaFixture::library(), new User(), $query);

        $this->assertCount(3, $this->recordedDql, 'The page, the count of the series that match, the count of all');
        $this->assertCompiles();
        foreach ($this->recordedDql as $dql) {
            $this->assertStringContainsString('s.library = :library', $dql);
        }
        $this->assertSame($query->q === null ? 0 : 2, substr_count($this->recordedDql[1], 's.title LIKE'), 'One condition for each word');
        // The collation of the path tells upper and lower case apart
        $this->assertSame($query->q === null ? 0 : 2, substr_count($this->recordedDql[1], 'LOWER(s.path) LIKE LOWER('));
        $this->assertStringNotContainsString('LIKE', $this->recordedDql[2]);
    }

    public function testTheStatistics(): void
    {
        new SeriesRepository($this->recordingRegistry(Series::class))->statistics(new User(), [1, 2]);

        $this->assertCompiles();
    }

    public function testTheSeriesWithVolumes(): void
    {
        $repository = new SeriesRepository($this->recordingRegistry(Series::class));
        $repository->findIdsWithVolumes();
        $repository->lastVolumes([1, 2]);

        $this->assertCount(2, $this->recordedDql);
        $this->assertCompiles();
        $this->assertStringEndsWith('ORDER BY s.releasesChecked ASC, s.title ASC', $this->recordedDql[0], 'The ones read longest ago first');
        $this->assertStringContainsString('s.library IS NOT NULL', $this->recordedDql[0], 'Not the ones stored before the libraries');
    }

    public function testTheSeriesOfEveryLibrary(): void
    {
        new SeriesRepository($this->recordingRegistry(Series::class))->findInLibraries();

        $this->assertCompiles();
        $this->assertStringContainsString('INNER JOIN s.library l', $this->recordedDql[0], 'Not the ones stored before the libraries');
        $this->assertStringContainsString('s.missing = :missing', $this->recordedDql[0]);
    }

    public function testTheLibraries(): void
    {
        $this->assertSame([], new LibraryRepository($this->recordingRegistry(Library::class))->findSummaries());

        $this->assertCount(1, $this->recordedDql, 'With the counts');
        $this->assertStringContainsString('s.missing = :missing', $this->recordedDql[0]);
        $this->assertCompiles();
    }

    public function testThePartsOfALibrary(): void
    {
        $repository = new PartRepository($this->recordingRegistry(Part::class));
        $repository->findInLibrary(MangaFixture::library(), [1, 2]);
        $repository->findIdsByLibrary(MangaFixture::library());

        $this->assertCount(2, $this->recordedDql);
        $this->assertCompiles();
        foreach ($this->recordedDql as $dql) {
            $this->assertStringContainsString('s.library = :library', $dql);
        }
    }

    public function testTheFirstParts(): void
    {
        new PartRepository($this->recordingRegistry(Part::class))->findFirst([1, 2]);

        $this->assertCompiles();
    }

    public function testWhatTheEntriesAreLinkedTo(): void
    {
        $repository = new ListLinkRepository($this->recordingRegistry(ListLink::class));
        $repository->findTargets('anilist');
        $repository->findTargets('anilist', 105398);

        $this->assertCompiles();
        $this->assertStringContainsString('((se.missing = :missing AND se.library IS NOT NULL) OR sh.id IS NOT NULL)', $this->recordedDql[0]);
    }

    private function assertCompiles(): void
    {
        foreach ($this->recordedDql as $dql) {
            ['sql' => $sql, 'deprecations' => $deprecations] = $this->compileDql($dql);
            $this->assertStringStartsWith('SELECT', $sql);
            $this->assertSame([], $deprecations, $dql);
        }
    }
}
