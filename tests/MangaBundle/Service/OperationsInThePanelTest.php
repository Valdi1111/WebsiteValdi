<?php

namespace App\Tests\MangaBundle\Service;

use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityLog;
use App\CoreBundle\Service\Activity\ActivityPublisher;
use App\MangaBundle\Service\Convert\ConversionProgress;
use App\MangaBundle\Service\CoverProgress;
use App\MangaBundle\Service\MangaOperationProgress;
use App\MangaBundle\Service\MetadataRefreshProgress;
use App\MangaBundle\Service\Release\ReleaseCheckProgress;
use App\MangaBundle\Service\ScanProgress;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Mercure\HubInterface;

/**
 * What the panel says of each operation of the manga: its name, its library, how it ended, and what is left to look at.
 */
class OperationsInThePanelTest extends TestCase
{
    private ActivityLog $log;

    protected function setUp(): void
    {
        $this->log = new ActivityLog(new ArrayAdapter(), new LockFactory(new InMemoryStore()), new Clock());
    }

    /**
     * @return iterable<string, array{class-string<MangaOperationProgress>, array<string, mixed>, list<mixed>, list<mixed>}>
     *         the operation, its run, the key, the title, the library, the link and the result, then the details
     */
    public static function operations(): iterable
    {
        $error = ['series' => 'A', 'part' => 'Chapter 1.zip', 'error' => 'It is broken.'];
        $errors = [['title' => 'Errors', 'items' => [['text' => 'A/Chapter 1.zip: It is broken.', 'link' => null], ['text' => 'B: It cannot be read.', 'link' => null]]]];
        $library = ['id' => 9, 'name' => 'Manhwa'];

        yield 'a scan' => [
            ScanProgress::class,
            ['processed' => 120, 'added' => 3, 'missing' => 1, 'errors' => [$error, ['series' => 'B', 'part' => null, 'error' => 'It cannot be read.']]],
            ['manga.scan.9', 'Scan', $library, '/libraries/9', '120 series: 3 added, 1 missing'],
            $errors,
        ];
        yield 'a scan that finds nothing new' => [
            ScanProgress::class,
            ['processed' => 120],
            ['manga.scan.9', 'Scan', $library, '/libraries/9', '120 series: no changes'],
            [],
        ];
        yield 'a refresh of the metadata' => [
            MetadataRefreshProgress::class,
            ['processed' => 12, 'errors' => [$error], 'unmatched' => [['id' => 5, 'title' => 'C']], 'work' => []],
            ['manga.metadata.9', 'Refresh metadata', $library, '/libraries/9', '12 done, 1 not matched'],
            [
                ['title' => 'Errors', 'items' => [$errors[0]['items'][0]]],
                ['title' => 'Not matched with a series of MangaBaka (open one to match it)', 'items' => [['text' => 'C', 'link' => '/libraries/9/series/5']]],
            ],
        ];
        yield 'a conversion' => [
            ConversionProgress::class,
            ['processed' => 3, 'errors' => [$error]],
            ['manga.conversion.9', 'Conversion to CBZ', $library, '/libraries/9', '2 converted'],
            [['title' => 'Errors', 'items' => [$errors[0]['items'][0]]]],
        ];
        yield 'the covers of every library' => [
            CoverProgress::class,
            ['processed' => 40, 'errors' => [['id' => 4] + $error]],
            ['manga.covers', 'Covers', null, null, '39 made'],
            [['title' => 'Errors', 'items' => [$errors[0]['items'][0]]]],
        ];
        yield 'a check for new volumes' => [
            ReleaseCheckProgress::class,
            ['processed' => 100, 'unlinked' => [['id' => 5, 'library_id' => 2, 'title' => 'C']], 'errors' => [['id' => 6, 'library_id' => 9, 'title' => 'D']]],
            ['manga.releases', 'New volumes', null, null, '100 series checked, 1 not matched'],
            [
                ['title' => 'Not matched with a series of MangaBaka', 'items' => [['text' => 'C', 'link' => '/libraries/2/series/5']]],
                ['title' => 'MangaBaka answered with an error, try again later', 'items' => [['text' => 'D', 'link' => '/libraries/9/series/6']]],
            ],
        ];
    }

    /**
     * @param class-string<MangaOperationProgress> $class
     * @param array<string, mixed>                 $run
     * @param list<mixed>                          $row
     * @param list<mixed>                          $details
     */
    #[DataProvider('operations')]
    public function testARunThatEnded(string $class, array $run, array $row, array $details): void
    {
        $publisher = new ActivityPublisher($this->log, $this->createStub(HubInterface::class), new Clock(), new NullLogger());
        $progress = $class === MetadataRefreshProgress::class
            ? new MetadataRefreshProgress(new ArrayAdapter(), new LockFactory(new InMemoryStore()), $publisher)
            : new $class(new ArrayAdapter(), $publisher);
        if (method_exists($progress, 'of')) {
            $progress = $progress->of(MangaFixture::library(9, name: 'Manhwa'));
        }

        $progress->save(['status' => 'completed'] + $run + $progress->start());

        [$shown] = $this->log->find(ActivitySite::Manga);
        $this->assertSame($row, [$shown['key'], $shown['title'], $shown['library'], $shown['link'], $shown['result']]);
        $this->assertSame($details !== [], $shown['has_details']);
        $this->assertSame($details, $this->log->details(ActivitySite::Manga, $shown['id']) ?? []);
    }

    /**
     * A file takes minutes, and only a scan that runs stops an admin who deletes the library.
     */
    public function testALibraryDeletedDuringAConversion(): void
    {
        $hub = $this->createMock(HubInterface::class);
        $hub->expects($this->exactly(2))->method('publish');
        $progress = new ConversionProgress(new ArrayAdapter(), new ActivityPublisher($this->log, $hub, new Clock(), new NullLogger()))->of(MangaFixture::library(9));
        $run = $progress->start();

        $this->log->forgetLibrary(ActivitySite::Manga, 9);
        $progress->save(['processed' => 1] + $run);
        $progress->save(['status' => 'completed', 'processed' => 2] + $run);

        $this->assertSame([], $this->log->find(ActivitySite::Manga));
    }
}
