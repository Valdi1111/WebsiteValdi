<?php

namespace App\MangaBundle\Service\Convert;

use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\MangaFile;
use App\MangaBundle\Model\NaturalOrder;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Makes a .cbz with the pages of a .cbr, and puts it in its place. The .cbr is deleted only once each page was read back
 * from the .cbz. An archive with something that would be lost is not converted.
 */
class CbrConverter
{
    /** What some programs write in an archive to say what it holds. It goes in the .cbz too */
    private const string INFORMATION = 'comicinfo.xml';
    /** What nobody would miss, with the hidden files: what Windows writes, and the notes of who made the archive */
    private const array SYSTEM_FILES = ['thumbs.db', 'desktop.ini'];
    private const array NOTES = ['txt', 'nfo', 'url', 'sfv'];
    /** A longer text can be a book */
    private const int MAX_NOTE = 64 * 1024;

    private readonly Filesystem $filesystem;

    /**
     * @param ?string $temporary where the pages are extracted, null for the temporary folder of the system
     */
    public function __construct(private readonly RarExtractor $extractor, private readonly ?string $temporary = null)
    {
        $this->filesystem = new Filesystem();
    }

    /**
     * @param string $file the absolute path of the .cbr
     *
     * @return string the path of the .cbz
     *
     * @throws MangaException when it cannot be converted: the .cbr is still there then, and nothing else
     */
    public function convert(string $file): string
    {
        clearstatcache(true);
        $target = substr($file, 0, -strlen(pathinfo($file, PATHINFO_EXTENSION))) . 'cbz';
        self::assertFree($target);
        if (!is_writable(dirname($file))) {
            throw MangaException::unreadable('The site cannot write in the folder of this file.');
        }

        $work = ($this->temporary ?? sys_get_temp_dir()) . '/manga-convert-' . bin2hex(random_bytes(8));
        // Hidden, so a scan does not see it, and next to the .cbr, so that it takes its place at once. The same name each
        // time: what a killed worker left is written over
        $new = dirname($file) . '/.convert-' . hash('xxh32', basename($file)) . '.tmp';
        try {
            $this->filesystem->mkdir($work . '/pages', 0700);
            // Through a link: in the name of the archive unrar gives a meaning to "*" and "?"
            $this->filesystem->symlink($file, $work . '/archive.rar');
            $this->extractor->extract($work . '/archive.rar', $work . '/pages');
            self::allow($work . '/pages');
            self::write($work . '/pages', $new);
            @chmod($new, 0664);
            self::sync($new);
            self::replace($file, $new, $target);
        } catch (IOException $e) {
            throw MangaException::unreadable('The temporary files of the conversion cannot be written: the disk may be full.', $e);
        } finally {
            $this->clean($work);
            // Another name of the .cbz, once it is in its place: only the name goes
            @unlink($new);
        }

        return $target;
    }

    /**
     * It throws nothing: the .cbz may be in its place already.
     */
    private function clean(string $folder): void
    {
        try {
            self::allow($folder);
            $this->filesystem->remove($folder);
        } catch (\Exception) {
            // A temporary folder that stays harms nothing
        }
    }

    /**
     * Lets the site read and delete a folder and all it holds: unrar gives them the modes they had when the archive was
     * made. Links are not followed.
     */
    private static function allow(string $path): void
    {
        if (is_link($path) || !file_exists($path)) {
            return;
        }
        chmod($path, is_dir($path) ? 0700 : 0600);
        foreach (is_dir($path) ? new \FilesystemIterator($path) : [] as $entry) {
            self::allow($entry->getPathname());
        }
    }

    /**
     * Writes the pages in their order, and reads them back.
     *
     * @throws MangaException
     */
    private static function write(string $folder, string $target): void
    {
        $files = self::list($folder);
        if (!array_any($files, MangaFile::isImage(...))) {
            throw MangaException::unreadable('There are no images in the archive.');
        }

        $zip = new \ZipArchive();
        $written = $zip->open($target, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true;
        foreach ($files as $index => $name) {
            // An image is already compressed
            $written = $written && $zip->addFile($folder . '/' . $name, $name) && $zip->setCompressionIndex($index, \ZipArchive::CM_STORE);
        }
        if (!$written || !@$zip->close()) {
            throw MangaException::unreadable('The .cbz cannot be written: the disk may be full.');
        }

        self::verify($folder, $files, $target);
    }

    /**
     * @return list<string> the files for the .cbz, in natural order
     *
     * @throws MangaException when there is one that would be lost
     */
    private static function list(string $folder): array
    {
        $files = $lost = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr($file->getPathname(), strlen($folder) + 1);
            $name = strtolower($file->getFilename());
            if (MangaFile::isHidden($path) || in_array($name, self::SYSTEM_FILES, true)) {
                continue;
            }
            // A link can lead anywhere: it is not followed
            $isFile = !$file->isLink() && $file->isFile();
            if ($isFile && (MangaFile::isImage($name) || $name === self::INFORMATION)) {
                $files[] = $path;
            } elseif (!$isFile || !in_array(pathinfo($name, PATHINFO_EXTENSION), self::NOTES, true) || $file->getSize() > self::MAX_NOTE) {
                $lost[] = $path;
            }
        }
        $order = static fn (string $path): string => $path;
        if ($lost !== []) {
            throw MangaException::unreadable(sprintf('It also holds "%s", which would be lost: convert it by hand.', mb_scrub(NaturalOrder::sort($lost, $order)[0])));
        }

        return NaturalOrder::sort($files, $order);
    }

    /**
     * @param list<string> $files
     *
     * @throws MangaException when the .cbz does not hold the same files
     */
    private static function verify(string $folder, array $files, string $target): void
    {
        $zip = new \ZipArchive();
        $isSame = $zip->open($target, \ZipArchive::RDONLY) === true && $zip->numFiles === count($files);
        foreach ($files as $name) {
            $page = $isSame ? $zip->getStream($name) : false;
            if ($page === false) {
                throw MangaException::unreadable('The .cbz does not hold the same pages: the .cbr stays.');
            }
            $crc = hash_init('crc32b');
            hash_update_stream($crc, $page);
            fclose($page);
            $isSame = hash_final($crc) === hash_file('crc32b', $folder . '/' . $name);
        }
        if (!$isSame) {
            throw MangaException::unreadable('The .cbz does not hold the same pages: the .cbr stays.');
        }
        $zip->close();
    }

    /**
     * Waits until the file is really on the disk: the .cbr goes next, and the power could too.
     *
     * @throws MangaException
     */
    private static function sync(string $file): void
    {
        $stream = @fopen($file, 'r+');
        if ($stream === false || !fsync($stream)) {
            throw MangaException::unreadable('The .cbz cannot be written: the disk may be full.');
        }
        fclose($stream);
    }

    /**
     * @throws MangaException
     */
    private static function replace(string $file, string $new, string $target): void
    {
        clearstatcache(true);
        if (!is_file($file)) {
            throw MangaException::unreadable('The .cbr was deleted during its conversion.');
        }
        // link() refuses a name that is taken, and rename() writes over it. Some file systems have no links
        if (!@link($new, $target)) {
            self::assertFree($target);
            if (!@rename($new, $target)) {
                throw MangaException::unreadable('The .cbz cannot be put next to the .cbr.');
            }
        }
        if (!@unlink($file)) {
            @unlink($target);
            throw MangaException::unreadable('The .cbr cannot be deleted, so it was not converted.');
        }
    }

    private static function assertFree(string $target): void
    {
        clearstatcache(true, $target);
        if (file_exists($target) || is_link($target)) {
            throw MangaException::unreadable(sprintf('There is already a "%s" next to it.', basename($target)));
        }
    }
}
