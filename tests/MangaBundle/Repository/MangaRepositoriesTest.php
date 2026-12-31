<?php

namespace App\Tests\MangaBundle\Repository;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Metadata\ContentRating;
use App\CoreBundle\Model\Metadata\MetadataFilter;
use App\CoreBundle\Model\Metadata\MetadataStatus;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\Api\SeriesListQuery;
use App\MangaBundle\Model\SeriesListFilter;
use App\MangaBundle\Model\SeriesListSort;
use App\MangaBundle\Repository\LibraryRepository;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\ProgressRepository;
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
     * @return iterable<string, array{0: SeriesListQuery, 1?: MetadataFilter}>
     */
    public static function queries(): iterable
    {
        foreach (SeriesListSort::cases() as $sort) {
            yield $sort->value => [new SeriesListQuery(q: 'heart 100%', sort: $sort)];
            yield $sort->value . ', the other way' => [new SeriesListQuery(sort: $sort, order: $sort->defaultDirection() === \SortDirection::Ascending ? 'desc' : 'asc')];
        }
        foreach (SeriesListFilter::cases() as $filter) {
            yield $filter->value => [new SeriesListQuery(filter: $filter)];
        }
        yield 'a translation group' => [new SeriesListQuery(group: 'Some Scans')];
        yield 'a type' => [new SeriesListQuery(type: 'manga')];
        yield 'the metadata' => [new SeriesListQuery(), new MetadataFilter('Comedy,Drama', 'Aki Author', MetadataStatus::Releasing, ContentRating::Safe, true)];
    }

    #[DataProvider('queries')]
    public function testSearch(SeriesListQuery $query, MetadataFilter $metadata = new MetadataFilter()): void
    {
        new SeriesRepository($this->recordingRegistry(Series::class))->search(MangaFixture::library(), new User(), $query, $metadata);

        $this->assertCount(6, $this->recordedDql, 'The page, the count of the series that match, the count of all, the count of the missing ones, the groups, the values of the metadata');
        $this->assertCompiles();
        foreach ($this->recordedDql as $dql) {
            $this->assertStringContainsString('s.library = :library', $dql);
            $this->assertStringContainsString('s.state <> :ignored', $dql);
        }
        $this->assertSame($query->q === null ? 0 : 2, substr_count($this->recordedDql[1], 's.title LIKE'), 'One condition for each word');
        // The collation of the path tells upper and lower case apart
        $this->assertSame($query->q === null ? 0 : 2, substr_count($this->recordedDql[1], 'LOWER(s.path) LIKE LOWER('));
        $this->assertSame($query->q === null ? 0 : 2, substr_count($this->recordedDql[1], 'LOWER(m.authors) LIKE LOWER('));
        $this->assertStringNotContainsString('LIKE', $this->recordedDql[2]);
        foreach (['m.genres LIKE :genre1' => !$metadata->isEmpty(), 'm.licensed = :licensed' => !$metadata->isEmpty(), 'm.type = :type' => $query->type !== null] as $condition => $expected) {
            $this->assertSame($expected ? [0, 1] : [], array_keys(array_filter($this->recordedDql, static fn (string $dql): bool => str_contains($dql, $condition))), 'Only in the page and in its count');
        }
        $this->assertStringNotContainsString('EXISTS', $this->recordedDql[2]);
        $this->assertStringContainsString('s.state = :missing OR EXISTS', $this->recordedDql[3]);
        $this->assertSame($query->group === null ? [] : [0, 1], array_keys(array_filter($this->recordedDql, static fn (string $dql): bool => str_contains($dql, 's.translationGroup = :group'))), 'Not in the counts of the library, nor in the list of the groups');
        $this->assertStringNotContainsString('LIKE', $this->recordedDql[3], 'Whatever is searched');
        $this->assertStringNotContainsString(':present', $query->filter === null ? implode($this->recordedDql) : '', 'The missing series are in the list and in its counts');
    }

    public function testTheFiltersOfTheListAreAboutOneUser(): void
    {
        foreach ([[SeriesListFilter::Unread, 0], [SeriesListFilter::Reading, 1], [SeriesListFilter::Read, 1]] as [$filter, $left]) {
            $this->recordedDql = [];
            new SeriesRepository($this->recordingRegistry(Series::class))->search(MangaFixture::library(), new User(), new SeriesListQuery(sort: SeriesListSort::Title, filter: $filter));

            foreach (array_slice($this->recordedDql, 0, 2) as $dql) {
                $this->assertStringContainsString('s.state = :present', $dql, 'A series that is gone is neither read nor unread');
                $this->assertStringContainsString('bpr.user = :user', $dql);
                $this->assertSame($left, substr_count($dql, 'lpr.user = :user AND lpr.finished = :finished'));
                $this->assertSame($left, substr_count($dql, 'lp.counted = :counted'), 'What is left, among the parts that count');
            }
            $this->assertSame($filter === SeriesListFilter::Unread, str_contains($this->recordedDql[0], 'NOT EXISTS (SELECT bp.id'));
            $this->assertSame($filter === SeriesListFilter::Read, str_contains($this->recordedDql[0], 'NOT EXISTS (SELECT lp.id'));
        }
    }

    public function testTheStatistics(): void
    {
        new SeriesRepository($this->recordingRegistry(Series::class))->statistics(new User(), [1, 2]);

        $this->assertCompiles();
        $this->assertSame(3, substr_count($this->recordedDql[0], 'p.state = :present AND p.counted = :counted'), 'The parts, the volumes and the ones that were read');
    }

    public function testTheTranslationGroups(): void
    {
        $this->assertSame([], new SeriesRepository($this->recordingRegistry(Series::class))->findTranslationGroups());

        $this->assertCompiles();
        $this->assertSame(['SELECT DISTINCT s.translationGroup FROM App\MangaBundle\Entity\Series s WHERE s.translationGroup IS NOT NULL ORDER BY s.translationGroup ASC'], $this->recordedDql);
    }

    public function testTheSeriesWithVolumes(): void
    {
        $repository = new SeriesRepository($this->recordingRegistry(Series::class));
        $repository->findIdsWithVolumes();
        $repository->volumes([1, 2]);

        $this->assertCount(2, $this->recordedDql);
        $this->assertCompiles();
        $this->assertStringEndsWith('ORDER BY s.releasesChecked ASC, s.title ASC', $this->recordedDql[0], 'The ones read longest ago first');
    }

    public function testTheSeriesOfEveryLibrary(): void
    {
        new SeriesRepository($this->recordingRegistry(Series::class))->findInLibraries();

        $this->assertCompiles();
        $this->assertStringContainsString('INNER JOIN s.library l', $this->recordedDql[0], 'The library is read with them');
        $this->assertStringContainsString('s.state = :present', $this->recordedDql[0]);
    }

    public function testTheLibraries(): void
    {
        $this->assertSame([], new LibraryRepository($this->recordingRegistry(Library::class))->findSummaries());

        $this->assertCount(1, $this->recordedDql, 'With the counts');
        $this->assertStringContainsString('s.state = :present', $this->recordedDql[0]);
        $this->assertCompiles();
    }

    public function testThePartsOfALibrary(): void
    {
        $repository = new PartRepository($this->recordingRegistry(Part::class));
        $repository->findInLibrary(MangaFixture::library(), [1, 2]);
        $repository->findIdsByLibrary(MangaFixture::library());
        $series = new SeriesRepository($this->recordingRegistry(Series::class));
        $series->findInLibrary(MangaFixture::library(), [1, 2]);
        $series->findIdsByLibrary(MangaFixture::library());

        $this->assertCount(4, $this->recordedDql);
        $this->assertCompiles();
        foreach ($this->recordedDql as $dql) {
            $this->assertStringContainsString('s.library = :library', $dql);
        }
        $this->assertSame([true, false, true, false], array_map(static fn (string $dql): bool => str_contains($dql, '.state <> :ignored'), $this->recordedDql), 'What an admin chooses, and everything');
    }

    public function testWhatARemovalTakes(): void
    {
        $this->assertSame(['parts' => 0, 'missing' => 0, 'size' => 0], new PartRepository($this->recordingRegistry(Part::class))->measure([1], [2]));
        $this->assertSame(0, new ProgressRepository($this->recordingRegistry(Progress::class))->countUsers([1], [2]));
        new ProgressRepository($this->recordingRegistry(Progress::class))->findRead([]);

        $this->assertStringNotContainsString('user', array_last($this->recordedDql), 'Of any user');
        $this->assertCount(3, $this->recordedDql);
        $this->assertCompiles();
        array_pop($this->recordedDql);
        foreach ($this->recordedDql as $dql) {
            $this->assertStringContainsString('p.series IN (:series) OR p.id IN (:parts)', $dql);
        }
    }

    public function testThePartsToRelinkWith(): void
    {
        $this->assertSame([], new PartRepository($this->recordingRegistry(Part::class))->findPresentKeys());

        $this->assertCompiles();
    }

    public function testTheFirstParts(): void
    {
        $repository = new PartRepository($this->recordingRegistry(Part::class));
        $repository->findFirst([1, 2]);
        $repository->findWithCover();

        $this->assertCompiles();
        $this->assertStringNotContainsString('MIN(', $this->recordedDql[0], 'Slow on a series with hundreds of parts');
        $this->assertStringContainsString('p.state = :present', $this->recordedDql[1], 'A cover cannot be made from a file that is gone');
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
