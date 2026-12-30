<?php

namespace App\Tests\MangaBundle\Repository;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\ProgressRepository;
use App\MangaBundle\Repository\SeriesRepository;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The queries of the home page compile against the mapping. They read the progress of one user only, and leave out what
 * is missing.
 */
class DashboardQueriesTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    public function testTheSeriesToContinue(): void
    {
        $this->assertSame([], new SeriesRepository($this->recordingRegistry(Series::class))->findIdsToContinue(new User(), 20));

        $dql = $this->assertOneQueryCompiles();
        $this->assertStringContainsString('pr.part = p AND pr.user = :user', $dql);
        $this->assertStringContainsString('op.part = o AND op.user = :user', $dql, 'What is left is of the same user');
        $this->assertStringContainsString('p.state = :present', $dql);
        $this->assertStringContainsString('s.state = :present', $dql);
        $this->assertStringContainsString('o.state = :present AND o.counted = :counted', $dql);
        $this->assertStringEndsWith('ORDER BY lastRead DESC, s.id DESC', $dql);
    }

    public function testTheProgressInTheParts(): void
    {
        $this->assertSame([], new ProgressRepository($this->recordingRegistry(Progress::class))->findBySeries(new User(), [1, 2]));

        $dql = $this->assertOneQueryCompiles();
        $this->assertStringContainsString('LEFT JOIN App\MangaBundle\Entity\Progress pr ON pr.part = p AND pr.user = :user', $dql, 'A part that only others opened is there, without their progress');
        $this->assertStringContainsString('p.state = :present', $dql);
        $this->assertStringEndsWith('ORDER BY p.position ASC', $dql);
    }

    public function testTheParts(): void
    {
        $repository = new PartRepository($this->recordingRegistry(Part::class));

        $repository->findWithSeries([1, 2]);
        $this->assertStringStartsWith('SELECT p, s', $this->assertOneQueryCompiles(), 'The series is not loaded one by one');

        $repository->findAdditions([1, 2]);
        $dql = $this->assertOneQueryCompiles();
        $this->assertStringContainsString('p.state = :present AND p.counted = :counted', $dql);
        $this->assertStringEndsWith('GROUP BY p.series, p.created ORDER BY p.created DESC', $dql, 'The newest addition is the first one');
    }

    private function assertOneQueryCompiles(): string
    {
        $this->assertCount(1, $this->recordedDql);
        $dql = array_pop($this->recordedDql);
        ['sql' => $sql, 'deprecations' => $deprecations] = $this->compileDql($dql);
        $this->assertStringStartsWith('SELECT', $sql);
        $this->assertSame([], $deprecations, $dql);

        return $dql;
    }
}
