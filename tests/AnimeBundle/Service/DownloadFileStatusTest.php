<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\LibraryFileStatus;
use App\AnimeBundle\Service\Library\DownloadFileStatus;
use App\AnimeBundle\Service\Library\LibraryScanner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The "file on disk" of the downloads table and detail.
 */
class DownloadFileStatusTest extends TestCase
{
    private string $base;
    private Filesystem $fs;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->base = sys_get_temp_dir() . '/anime-file-status-' . bin2hex(random_bytes(4));
        $this->fs->mkdir($this->base . '/0000-temp');
        $this->fs->dumpFile($this->base . '/Show/Stagione 1/Show_Ep_01.mp4', 'x');
        $this->fs->dumpFile($this->base . '/Show/Stagione 1/Show_Ep_02.mp4.part', 'x');
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->base);
    }

    public function testStatusOfCompletedDownloadsOnly(): void
    {
        $status = new DownloadFileStatus(new LibraryScanner(new LibraryRoots($this->base), '/0000-temp'));

        self::assertSame(LibraryFileStatus::present, $status->of($this->download(1, 'Show_Ep_01.mp4')));
        self::assertSame(LibraryFileStatus::partial, $status->of($this->download(2, 'Show_Ep_02.mp4')));
        self::assertSame(LibraryFileStatus::missing, $status->of($this->download(3, 'Show_Ep_03.mp4')));
        self::assertSame(LibraryFileStatus::missing, $status->of($this->download(4, 'Show_Ep_04.mp4', '/Gone')));
        self::assertNull($status->of($this->download(5, 'Show_Ep_05.mp4')->setState(EpisodeDownloadState::created)));
    }

    public function testAnUnreachableLibraryGivesUnknown(): void
    {
        $status = new DownloadFileStatus(new LibraryScanner(new LibraryRoots($this->base . '/nope'), '/0000-temp'));

        self::assertSame(LibraryFileStatus::unknown, $status->of($this->download(1, 'Show_Ep_01.mp4')));
    }

    public function testAFilmIsLookedForInTheFilmsLibrary(): void
    {
        $this->fs->dumpFile($this->base . '-films/Suzume (2022)/Suzume.mp4', 'x');
        $status = new DownloadFileStatus(new LibraryScanner(new LibraryRoots($this->base, $this->base . '-films'), '/0000-temp'));

        try {
            self::assertSame(LibraryFileStatus::present, $status->of($this->download(1, 'Suzume.mp4', '/Suzume (2022)')->setLibrary(Library::films)));
            self::assertSame(LibraryFileStatus::missing, $status->of($this->download(2, 'Suzume.mp4', '/Suzume (2022)')), 'not in the series library');
            // A films library that cannot be read says nothing about its films, the series library still answers
            $this->fs->remove($this->base . '-films');
            $status->reset();
            self::assertSame(LibraryFileStatus::unknown, $status->of($this->download(1, 'Suzume.mp4', '/Suzume (2022)')->setLibrary(Library::films)));
            self::assertSame(LibraryFileStatus::present, $status->of($this->download(3, 'Show_Ep_01.mp4')));
        } finally {
            $this->fs->remove($this->base . '-films');
        }
    }

    private function download(int $id, string $file, string $folder = '/Show/Stagione 1'): EpisodeDownload
    {
        $download = new EpisodeDownload()->setFolder($folder)->setFile($file)->setState(EpisodeDownloadState::completed);
        new \ReflectionProperty(EpisodeDownload::class, 'id')->setValue($download, $id);

        return $download;
    }
}
