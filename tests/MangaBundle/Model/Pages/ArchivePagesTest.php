<?php

namespace App\Tests\MangaBundle\Model\Pages;

use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\Pages\ArchivePages;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\TestCase;

class ArchivePagesTest extends TestCase
{
    private MangaFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testThePagesAreTheImagesInNaturalOrder(): void
    {
        $file = $this->fixture->archive('a.zip', [
            'inner/10.jpg' => 'ten',
            'inner/2.PNG' => 'two',
            'inner/1.webp' => 'one',
            'ComicInfo.xml' => '<a/>',
            'page.svg' => '<svg/>',
            '.hidden.jpg' => 'x',
            '__MACOSX/inner/._1.webp' => 'x',
            'folder/' => '',
        ]);

        $pages = ArchivePages::read($file);

        $this->assertSame(3, $pages->count());
        $this->assertSame(['one', 'two', 'ten'], array_map(static fn (int $page): string => stream_get_contents($pages->open($page)), [1, 2, 3]));
        $this->assertSame([3, 3], [$pages->getPageSize(1), $pages->getPageSize(3)]);
        $this->assertNotSame($pages->getPageHash(1), $pages->getPageHash(2));
        $this->assertFalse($pages->hasDocuments());
    }

    /**
     * An entry is read inside the archive: its path means nothing for the disk.
     */
    public function testEntriesThatPointOutside(): void
    {
        $outside = $this->fixture->file('outside.jpg', 'secret');
        $file = $this->fixture->archive('sub/a.zip', ['../outside.jpg' => 'left out', $outside => 'inside']);

        $pages = ArchivePages::read($file);

        $this->assertSame(1, $pages->count());
        $this->assertSame('inside', stream_get_contents($pages->open(1)));
        $this->assertSame('secret', file_get_contents($outside));
    }

    public function testBooksInside(): void
    {
        $this->assertTrue(ArchivePages::read($this->fixture->archive('a.zip', ['cover.jpg' => 'x', 'Vol 1.epub' => 'x']))->hasDocuments());
    }

    public function testTheVersionChangesWithTheFile(): void
    {
        $file = $this->fixture->archive('a.zip', ['1.jpg' => 'one']);
        $version = ArchivePages::read($file)->getVersion();
        $this->assertSame($version, ArchivePages::read($file)->getVersion());

        $this->fixture->touch('a.zip', time() - 100);

        $this->assertNotSame($version, ArchivePages::read($file)->getVersion());
    }

    public function testFilesThatCannotBeRead(): void
    {
        $locked = $this->fixture->file('locked.cbz', '');
        $zip = new \ZipArchive();
        $zip->open($locked, \ZipArchive::OVERWRITE);
        $zip->addFromString('1.jpg', 'one');
        $zip->setEncryptionName('1.jpg', \ZipArchive::EM_AES_256, 'password');
        $zip->close();

        foreach ([
            'The file is empty or cannot be read.' => $this->fixture->file('empty.cbz', ''),
            'The file is not a readable zip archive.' => $this->fixture->file('broken.cbz', 'not a zip'),
            'The archive is protected by a password.' => $locked,
        ] as $message => $file) {
            try {
                ArchivePages::read($file);
                $this->fail($file);
            } catch (MangaException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }
}
