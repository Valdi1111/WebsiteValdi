<?php

namespace App\Tests\MangaBundle\Model\Pages;

use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\Pages\FolderPages;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\TestCase;

class FolderPagesTest extends TestCase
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
        foreach (['10.jpg' => 'the ten', '2.jpg' => 'two', '1.jpg' => 'one', 'notes.txt' => 'x', '.hidden.jpg' => 'x', 'sub/3.jpg' => 'x'] as $name => $content) {
            $this->fixture->file('Chapter 1/' . $name, $content);
        }
        $secret = $this->fixture->file('secret.jpg', 'secret');
        symlink($secret, $this->fixture->root . '/Chapter 1/3.jpg');

        $pages = FolderPages::read($this->fixture->root . '/Chapter 1');

        $this->assertSame(3, $pages->count(), 'Neither the link nor the other files');
        $this->assertSame(['one', 'two', 'the ten'], array_map(static fn (int $page): string => stream_get_contents($pages->open($page)), [1, 2, 3]));
        $this->assertSame(7, $pages->getPageSize(3));
        $this->assertSame(13, $pages->getSize());
    }

    public function testTheVersionChangesWithAnImage(): void
    {
        $folder = $this->fixture->folder('A', ['1.jpg', '2.jpg']);
        $time = time() - 1000;
        foreach (['A/1.jpg', 'A/2.jpg', 'A'] as $path) {
            $this->fixture->touch($path, $time);
        }
        $version = FolderPages::read($folder)->getVersion();
        $this->assertSame($version, FolderPages::read($folder)->getVersion());

        $this->fixture->file('A/2.jpg', MangaFixture::image('another one'));
        $this->fixture->touch('A', $time);
        $written = FolderPages::read($folder)->getVersion();
        $this->assertNotSame($version, $written, 'An image written over, which does not change the time of the folder');

        $this->fixture->file('A/2.jpg', MangaFixture::image('one more') . 'x');
        foreach (['A/2.jpg', 'A'] as $path) {
            $this->fixture->touch($path, $time);
        }
        $this->assertNotContains(FolderPages::read($folder)->getVersion(), [$version, $written], 'Another size with the old time');
    }

    public function testAMissingFolder(): void
    {
        $this->expectException(MangaException::class);

        FolderPages::read($this->fixture->root . '/nothing');
    }
}
