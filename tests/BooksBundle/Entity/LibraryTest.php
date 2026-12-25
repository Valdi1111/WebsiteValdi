<?php

namespace App\Tests\BooksBundle\Entity;

use App\BooksBundle\Entity\Library;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\TestCase;

/**
 * The folder of a library whose disk is not mounted: it is unavailable, and looking at it never creates it. Flysystem
 * would, and the books would then be missing from an empty library instead.
 */
class LibraryTest extends TestCase
{
    private EpubFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testALibraryWithItsFolder(): void
    {
        mkdir($this->fixture->path('library/Saga'), recursive: true);
        $library = (new Library())->setBasePath($this->fixture->path('library'));

        $this->assertTrue($library->isAvailable());
        $this->assertTrue($library->getFilesystem()->directoryExists('/Saga'));
    }

    public function testLookingAtAMissingFolderDoesNotCreateIt(): void
    {
        $missing = $this->fixture->path('not mounted');
        $library = (new Library())->setBasePath($missing);

        $this->assertFalse($library->isAvailable());
        $this->assertFalse($library->getFilesystem()->directoryExists('/Saga'));
        $this->assertSame([], $library->getFilesystem()->listContents('/', true)->toArray());
        $this->assertDirectoryDoesNotExist($missing);
        $this->assertFalse($library->isAvailable());
    }

    public function testALibraryWithoutAFolderYet(): void
    {
        $this->assertFalse((new Library())->isAvailable());
    }
}
