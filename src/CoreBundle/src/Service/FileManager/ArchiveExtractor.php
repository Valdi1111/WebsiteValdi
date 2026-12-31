<?php

namespace App\CoreBundle\Service\FileManager;

use App\CoreBundle\Exception\FileManagerException;
use App\CoreBundle\Message\FileManager\ExtractArchiveMessage;
use App\CoreBundle\Model\FileManager\FileManagerRoot;
use App\CoreBundle\Model\FileManager\PartialUpload;
use League\Flysystem\CorruptedPathDetected;
use League\Flysystem\Filesystem;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Path;

/**
 * Extracts a .zip file of a file manager, on the worker. The content goes in a new folder with the name of the archive,
 * next to it. When the archive holds one folder or one file only, that one goes there directly.
 *
 * - All or nothing: the files are in the hidden folder of the uploads (PartialUpload) until the last one is whole, then
 *   one rename puts them in their place.
 * - Nothing is replaced: a name in use gets a number (FileMover::putNumbered()).
 * - The archive can come from anywhere. Its names cannot leave the folder, and a symbolic link or a password refuses it.
 *   Each file is compared with the size and the checksum that the archive gives for it.
 *
 * @phpstan-type Entry array{index: int, name: string, size: int}
 */
class ArchiveExtractor
{
    /** Bytes of a file between two looks at whether the extraction goes on */
    private const int CHUNK = 32 * 1024 ** 2;

    public function __construct(
        private readonly FileMover       $mover,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param \Closure(int, int): bool $goesOn called before each file, and each part of a large one, with the bytes
     *                                         written so far and the ones of the whole content: false stops
     *
     * @return string|null the folder to open to see what is new: the one that was made, or the one of the archive when
     *                     it held one file. Null when it was stopped: nothing has changed
     *
     * @throws FileManagerException why it could not be done: nothing has changed. 503 when the disk is not there
     */
    public function extract(ExtractArchiveMessage $message, \Closure $goesOn): ?string
    {
        $root = new FileManagerRoot($message->folder);
        $archive = $root->entry($message->archive);
        try {
            $file = $root->absolute($archive);
            if (!is_file($file) || !is_readable($file)) {
                throw FileManagerException::conflict('It is no longer there, or the server cannot read it.');
            }
            $zip = new \ZipArchive();
            if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
                throw FileManagerException::conflict('It is damaged, or it is not a zip archive.');
            }
            $entries = self::entriesOf($zip);
            $this->mover->checkRoom($root, Path::getDirectory($archive), array_sum(array_column($entries, 'size')));
            $temporary = self::temporary($root, $message);
            try {
                $temporary->startFolder();
                // The names of the archive are checked as the ones of the uploads, in this folder
                $content = new FileManagerRoot($temporary->file());

                return $this->write($zip, $entries, $content, $goesOn) ? $this->putInPlace($content, $temporary, $root, $archive) : null;
            } finally {
                $temporary->cancel();
            }
        } catch (FileManagerException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Its message can have the paths of the server: it is for the log
            $this->logger->error('The archive {path} could not be extracted: {error}', ['path' => $archive, 'error' => $e->getMessage(), 'exception' => $e]);

            throw FileManagerException::conflict('The server could not do it: the reason is in the log of the site.');
        }
    }

    /**
     * Deletes the temporary folder that a killed worker left of an extraction.
     *
     * @throws FileManagerException
     */
    public function clean(ExtractArchiveMessage $message): void
    {
        self::temporary(new FileManagerRoot($message->folder), $message)->cancel();
    }

    private static function temporary(FileManagerRoot $root, ExtractArchiveMessage $message): PartialUpload
    {
        $folder = Path::getDirectory($message->archive);
        // Only when a message is given again: the folder can be gone
        while (!is_dir($root->absolute($folder))) {
            $folder = Path::getDirectory($folder);
        }

        return new PartialUpload($root, $root->filesystem(), str_replace('-', '', $message->id), PartialUpload::folderOn($root, $folder));
    }

    /**
     * What the archive says it holds.
     *
     * @return list<Entry>
     */
    private static function entriesOf(\ZipArchive $zip): array
    {
        $entries = [];
        for ($index = 0; $index < $zip->numFiles; ++$index) {
            ['name' => $name, 'size' => $size, 'encryption_method' => $encryption] = $zip->statIndex($index);
            // "./a.txt" is "a.txt", and "./" the folder itself: "tar -a -cf a.zip ." writes them
            $name = preg_replace('~(^|/)(?:\./)+~', '$1', $name);
            if ($name === '') {
                continue;
            }
            // What macOS adds about the files: with it, every archive of a Mac would hold two folders
            if (str_starts_with($name, '__MACOSX/')) {
                continue;
            }
            if ($encryption !== \ZipArchive::EM_NONE) {
                throw FileManagerException::conflict('It is protected by a password.');
            }
            $zip->getExternalAttributesIndex($index, $system, $attributes);
            // The mode of the file on Unix
            if (($attributes >> 16 & 0170000) === 0120000) {
                throw FileManagerException::conflict(sprintf('It holds a symbolic link: "%s".', $name));
            }
            if ($size < 0) {
                // 2^63 bytes or more: no archive holds that, and nothing would limit what is written
                throw self::damaged($name);
            }
            $entries[] = ['index' => $index, 'name' => $name, 'size' => $size];
        }
        if ($entries === []) {
            throw FileManagerException::conflict('It is empty.');
        }

        return $entries;
    }

    /**
     * @param list<Entry>              $entries
     * @param FileManagerRoot          $content the temporary folder
     * @param \Closure(int, int): bool $goesOn
     *
     * @return bool false when it was stopped
     */
    private function write(\ZipArchive $zip, array $entries, FileManagerRoot $content, \Closure $goesOn): bool
    {
        $filesystem = $content->filesystem();
        // All of them before the first file is written
        $paths = array_map(static fn (array $entry): string => self::pathOf($entry['name'], $content, $filesystem), $entries);
        $total = array_sum(array_column($entries, 'size'));
        $written = 0;
        foreach ($entries as $i => ['index' => $index, 'name' => $name, 'size' => $size]) {
            // The adapter would make the folder again, also where a disk is not mounted any more
            clearstatcache();
            if (!is_dir($content->absolute('/'))) {
                throw new \RuntimeException('The temporary folder is gone.');
            }
            if (str_ends_with($name, '/')) {
                $filesystem->createDirectory($paths[$i]);
                continue;
            }
            if ($content->isTaken($paths[$i])) {
                throw FileManagerException::conflict(sprintf('It holds "%s" twice.', $name));
            }
            $source = $zip->getStreamIndex($index);
            if ($source === false) {
                throw FileManagerException::conflict(sprintf('"%s" cannot be read: %s.', $name, $zip->getStatusString()));
            }
            $filesystem->write($paths[$i], '');
            $target = fopen($content->absolute($paths[$i]), 'r+b');
            try {
                $left = $size;
                do {
                    if (!$goesOn($written, $total)) {
                        return false;
                    }
                    error_clear_last();
                    $chunk = (int) @stream_copy_to_stream($source, $target, min(self::CHUNK, $left));
                    $written += $chunk;
                    $left -= $chunk;
                } while ($chunk > 0 && $left > 0);
                if ($left > 0) {
                    // Somebody else may have filled the disk
                    $this->mover->checkRoom($content, '/', $left);
                    // The archive is good: a file too large for its disk, for example
                    $error = error_get_last()['message'] ?? '';
                    if (str_contains($error, 'Write of')) {
                        throw new \RuntimeException($error);
                    }
                }
                // One more byte: a file can be larger than the archive says, and its checksum is compared at its end
                if ($left > 0 || @fread($source, 1) !== '') {
                    throw self::damaged($name);
                }
            } finally {
                fclose($source);
                fclose($target);
            }
        }

        return true;
    }

    private static function damaged(string $name): FileManagerException
    {
        return FileManagerException::conflict(sprintf('It is damaged: "%s" is not as the archive describes it.', $name));
    }

    private static function pathOf(string $name, FileManagerRoot $content, Filesystem $filesystem): string
    {
        try {
            $path = $content->descendant('/', rtrim($name, '/'));
            // Flysystem has rules of its own: no control characters
            $filesystem->has($path);

            return $path;
        } catch (FileManagerException|CorruptedPathDetected) {
            throw FileManagerException::conflict(sprintf('It holds a name that the file manager does not accept: "%s".', $name));
        }
    }

    /**
     * @return string the folder to open to see it
     */
    private function putInPlace(FileManagerRoot $content, PartialUpload $temporary, FileManagerRoot $root, string $archive): string
    {
        $folder = Path::getDirectory($archive);
        clearstatcache();
        if (!is_dir($root->absolute($folder))) {
            throw FileManagerException::conflict(sprintf('The folder "%s" is no longer there.', $folder));
        }
        $names = array_values(array_diff(scandir($content->absolute('/')), ['.', '..']));
        $isAlone = count($names) === 1;
        $isFolder = !$isAlone || is_dir($content->absolute('/' . $names[0]));
        $name = $isAlone ? $names[0] : Path::getFilenameWithoutExtension($archive);
        try {
            $wanted = $root->child($folder, $name);
        } catch (FileManagerException) {
            // "..zip", for example
            throw FileManagerException::conflict(sprintf('A folder cannot have its name, "%s".', $name));
        }
        $path = $this->mover->putNumbered(
            $root,
            $wanted,
            static fn (string $path) => $temporary->finish($path, $isAlone ? '/' . $names[0] : ''),
            $isFolder,
        );

        return $isFolder ? $path : $folder;
    }
}
