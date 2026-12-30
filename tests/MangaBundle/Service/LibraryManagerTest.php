<?php

namespace App\Tests\MangaBundle\Service;

use App\CoreBundle\Exception\LibraryConflictException;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityLog;
use App\CoreBundle\Service\Activity\ActivityPublisher;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Repository\LibraryRepository;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\SeriesRepository;
use App\MangaBundle\Service\CoverStore;
use App\MangaBundle\Service\CoverUrlGenerator;
use App\MangaBundle\Service\LibraryManager;
use App\MangaBundle\Service\LibraryRoots;
use App\MangaBundle\Service\PartCache;
use App\MangaBundle\Service\ScanProgress;
use App\Tests\MangaBundle\MangaFixture;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Mercure\HubInterface;

/**
 * Adding and deleting a library of the manga. The checks on the name and the folder are the ones of the books, covered by
 * their LibraryManagerTest.
 */
class LibraryManagerTest extends TestCase
{
    private MangaFixture $fixture;

    /** @var list<mixed> what is saved and removed, in order */
    private array $calls = [];
    private ScanProgress $scanProgress;
    private ActivityLog $activityLog;
    private ArrayAdapter $pageSizes;

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
        $this->activityLog = new ActivityLog(new ArrayAdapter(), new LockFactory(new InMemoryStore()), new Clock());
        $this->scanProgress = new ScanProgress(new ArrayAdapter(), new ActivityPublisher($this->activityLog, $this->createStub(HubInterface::class), new Clock(), new NullLogger()));
        $this->pageSizes = new ArrayAdapter();
        $this->fixture->archive('Manga/A/Chapter 1.zip', ['1.jpg']);
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testAddsALibrary(): void
    {
        $library = $this->manager([])->create(' Manga ', $this->fixture->root . '/Manga/');

        $this->assertSame(['Manga', $this->fixture->root . '/Manga'], [$library->getName(), $library->getBasePath()]);
        $this->assertSame([['persist', $library], 'flush'], $this->calls);
    }

    public function testDeletesALibraryWithWhatWasMadeOfItsParts(): void
    {
        foreach (['11', '13'] as $part) {
            $this->pageSizes->save($this->pageSizes->getItem($part)->set('sizes'));
        }
        foreach (['parts/12', 'parts/13', 'series/5', 'series/6'] as $cover) {
            $this->fixture->file("covers/$cover/0123456789abcdef", 'image');
        }
        $library = MangaFixture::library(folder: $this->fixture->root . '/Manga');

        $this->manager([11, 12], [5])->delete($library);

        $this->assertSame(['11', '12'], $this->calls[0][1]);
        $this->assertSame(['parts/11', 'parts/12', 'series/5'], array_map(static fn (array $call): string => $call[1][0], array_slice($this->calls, 1, 3)), 'The covers that are not a first page');
        foreach (array_slice($this->calls, 0, 4) as $call) {
            $this->assertSame(['covers', CoverUrlGenerator::FILTERS], [$call[0], $call[2]]);
        }
        $this->assertSame([['remove', $library], 'flush'], array_slice($this->calls, 4));
        $this->assertSame(['parts/13', 'series/6'], array_map(fn (string $folder): string => substr($folder, strlen($this->fixture->root . '/covers/')), glob($this->fixture->root . '/covers/*/*')), 'The ones an admin chose, never the ones of another library');
        $this->assertSame([false, true], [$this->pageSizes->hasItem('11'), $this->pageSizes->hasItem('13')]);
        $this->assertFileExists($this->fixture->root . '/Manga/A/Chapter 1.zip');
    }

    public function testALibraryWithoutPartsRemovesNoCover(): void
    {
        $this->manager([])->delete($library = MangaFixture::library());

        $this->assertSame([['remove', $library], 'flush'], $this->calls, 'Without a path the cache would remove the covers of every library');
    }

    public function testALibraryBeingScannedIsNotDeleted(): void
    {
        $library = MangaFixture::library();
        $this->scanProgress->of($library)->start();

        try {
            $this->manager([11])->delete($library);
            $this->fail('The series that it adds are not in the confirmation');
        } catch (LibraryConflictException $e) {
            $this->assertSame('A scan of this library is running: delete it when the scan is over.', $e->getMessage());
        }
        $this->assertSame([], $this->calls);
    }

    public function testAScanThatWaitsLeavesThePanelWithItsLibrary(): void
    {
        $this->scanProgress->of($library = MangaFixture::library(1))->queue();
        $this->scanProgress->of(MangaFixture::library(2))->queue();

        $this->manager([])->delete($library);

        $this->assertSame(['manga.scan.2'], array_column($this->activityLog->find(ActivitySite::Manga), 'key'), 'The worker finds no library, and says nothing of its end');
    }

    /**
     * @param list<int> $parts  the ids of the parts of the library
     * @param list<int> $series the ids of its series
     */
    private function manager(array $parts, array $series = []): LibraryManager
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        foreach (['persist', 'remove'] as $method) {
            $entityManager->method($method)->willReturnCallback(function (Library $library) use ($method): void {
                $this->calls[] = [$method, $library];
            });
        }
        $entityManager->method('flush')->willReturnCallback(function (): void {
            $this->calls[] = 'flush';
        });
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('remove')->willReturnCallback(function (array $paths, array $filters): void {
            $this->calls[] = ['covers', $paths, $filters];
        });

        return new LibraryManager(
            $entityManager,
            $this->createStub(LibraryRepository::class),
            $this->createConfiguredStub(SeriesRepository::class, ['findIdsByLibrary' => $series]),
            $this->createConfiguredStub(PartRepository::class, ['findIdsByLibrary' => $parts]),
            new PartCache($cacheManager, $this->pageSizes, new CoverStore($this->fixture->root . '/covers', $cacheManager)),
            $this->scanProgress,
            new LibraryRoots([$this->fixture->root]),
            new LockFactory(new InMemoryStore()),
            $this->activityLog,
        );
    }
}
