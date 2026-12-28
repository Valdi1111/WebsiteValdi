<?php

namespace App\Tests\MangaBundle\Service;

use App\CoreBundle\Exception\LibraryConflictException;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Repository\LibraryRepository;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Service\CoverUrlGenerator;
use App\MangaBundle\Service\LibraryManager;
use App\MangaBundle\Service\LibraryRoots;
use App\MangaBundle\Service\PartCache;
use App\MangaBundle\Service\ScanProgress;
use App\Tests\MangaBundle\MangaFixture;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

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
    private ArrayAdapter $pageSizes;

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
        $this->scanProgress = new ScanProgress(new ArrayAdapter());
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
        $library = MangaFixture::library(folder: $this->fixture->root . '/Manga');

        $this->manager([11, 12])->delete($library);

        $this->assertSame([['covers', ['11', '12'], CoverUrlGenerator::FILTERS], ['remove', $library], 'flush'], $this->calls);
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
            $this->fail('The series that join it now are not in the confirmation');
        } catch (LibraryConflictException $e) {
            $this->assertSame('A scan of this library is running: delete it when the scan is over.', $e->getMessage());
        }
        $this->assertSame([], $this->calls);
    }

    /**
     * @param list<int> $parts the ids of the parts of the library
     */
    private function manager(array $parts): LibraryManager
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
            $this->createConfiguredStub(PartRepository::class, ['findIdsByLibrary' => $parts]),
            new PartCache($cacheManager, $this->pageSizes),
            $this->scanProgress,
            new LibraryRoots([$this->fixture->root]),
            new LockFactory(new InMemoryStore()),
        );
    }
}
