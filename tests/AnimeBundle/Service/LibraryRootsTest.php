<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Service\Downloader\YoutubeDlDownloader;
use App\AnimeBundle\Service\AnimeStorage;
use App\AnimeBundle\Exception\LibraryUnavailableException;
use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Service\Library\LibraryScanner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The two libraries: the films one is optional (an empty ANIME_FILM_FOLDER means none), paths are always a library
 * and a folder, and a move between them needs one filesystem.
 */
class LibraryRootsTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/anime-roots-' . bin2hex(random_bytes(4));
        new Filesystem()->mkdir([$this->base . '/Anime/0000-temp', $this->base . '/Anime Film']);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->base);
    }

    public function testWithoutFilmFolderThereIsOnlyTheSeriesLibrary(): void
    {
        foreach ([null, '', '  '] as $empty) {
            $roots = new LibraryRoots($this->base . '/Anime', $empty);
            self::assertSame([Library::series], $roots->enabled());
            self::assertFalse($roots->isEnabled(Library::films));
            self::assertNull($roots->sameFilesystem());
        }

        $this->expectException(\LogicException::class);
        new LibraryRoots($this->base . '/Anime', '')->root(Library::films);
    }

    public function testEveryPathIsALibraryAndAFolder(): void
    {
        $roots = new LibraryRoots($this->base . '/Anime', $this->base . '/Anime Film');

        self::assertSame([Library::series, Library::films], $roots->enabled());
        self::assertSame($this->base . '/Anime/Show/Stagione 1/A.mp4', $roots->absolute(Library::series, '/Show/Stagione 1', 'A.mp4'));
        self::assertSame($this->base . '/Anime Film/Suzume (2022)', $roots->absolute(Library::films, '/Suzume (2022)'));
        self::assertTrue($roots->sameFilesystem(), 'two folders of the temporary disk');
    }

    public function testAFilmsLibraryThatCannotBeReadHasNoFilesystemAndIsUnreachable(): void
    {
        $roots = new LibraryRoots($this->base . '/Anime', $this->base . '/Nope');
        $scanner = new LibraryScanner($roots, '/0000-temp');

        self::assertNull($roots->sameFilesystem());
        self::assertStringContainsString('films library folder', (string) $scanner->unreachableReason(Library::films));
        self::assertNull($scanner->unreachableReason(Library::series));
        self::assertNotNull($scanner->firstUnreachableReason([Library::series, Library::films]));
        self::assertStringContainsString('not configured', (string) new LibraryScanner(new LibraryRoots($this->base . '/Anime'), '/0000-temp')->unreachableReason(Library::films));

        // An empty films library is fine: a new one is empty
        self::assertNull(new LibraryScanner(new LibraryRoots($this->base . '/Anime', $this->base . '/Anime Film'), '/0000-temp')->unreachableReason(Library::films));
    }

    public function testTheFilmsLibraryFolderIsNeverCreated(): void
    {
        $missing = $this->base . '/Unmounted/Anime Film';
        $roots = new LibraryRoots($this->base . '/Anime', $missing);

        foreach ([
            fn() => $roots->existingRoot(Library::films),
            // The local Flysystem adapter creates a missing root when it is built
            fn() => new AnimeStorage($roots)->of(Library::films)->fileExists('/Film (2022)/Film.mp4'),
            // yt-dlp creates the missing folders of its download path
            fn() => new YoutubeDlDownloader('/bin/false', $roots)->download(new EpisodeDownload()->setLibrary(Library::films)->setFolder('/Film (2022)')->setFile('Film.mp4')),
        ] as $write) {
            try {
                $write();
                self::fail('A films library without folder must refuse');
            } catch (LibraryUnavailableException $e) {
                self::assertStringContainsString('does not exist', $e->getMessage());
            }
            self::assertDirectoryDoesNotExist($this->base . '/Unmounted');
        }

        // Without ANIME_FILM_FOLDER: the same refusal, never a LogicException
        $this->expectException(LibraryUnavailableException::class);
        new AnimeStorage(new LibraryRoots($this->base . '/Anime'))->of(Library::films);
    }

    public function testAnExistingFilmsLibraryIsUsed(): void
    {
        $roots = new LibraryRoots($this->base . '/Anime', $this->base . '/Anime Film');

        self::assertSame($this->base . '/Anime Film', $roots->existingRoot(Library::films));
        self::assertFalse(new AnimeStorage($roots)->of(Library::films)->fileExists('/Film (2022)/Film.mp4'));
        self::assertSame($this->base . '/Anime', $roots->existingRoot(Library::series));
    }

    public function testMessagesNameTheFilmsLibrary(): void
    {
        self::assertSame('/Show/Stagione 1/A.mp4', Library::series->display('/Show/Stagione 1', 'A.mp4'));
        self::assertSame('Films library: /Suzume (2022)', Library::films->display('/Suzume (2022)'));
        self::assertSame('Films library: /A.mp4', Library::films->display('/', 'A.mp4'));
    }
}
