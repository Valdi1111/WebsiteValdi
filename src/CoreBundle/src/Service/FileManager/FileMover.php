<?php

namespace App\CoreBundle\Service\FileManager;

use App\CoreBundle\Exception\FileManagerException;
use App\CoreBundle\Message\FileManager\PasteFilesMessage;
use App\CoreBundle\Model\FileManager\FileManagerRoot;
use App\CoreBundle\Model\FileManager\PartialUpload;
use App\CoreBundle\Repository\OpenedFileRepository;
use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;

/**
 * Puts a file of a file manager into another of its folders: rename() when the folder is on the same disk, which the
 * request does, and copy() on the worker.
 *
 * - No file is ever replaced: whether its name is free is decided when the file takes it, under a lock.
 * - A copy has a temporary name until it is whole (PartialUpload), so a copy that fails, is stopped or is killed never
 *   looks like the file.
 * - The original of a move is deleted last.
 */
class FileMover
{
    /** Bytes between two looks at whether the copy goes on */
    private const int CHUNK = 32 * 1024 ** 2;

    public function __construct(
        private readonly LockFactory          $lockFactory,
        private readonly OpenedFileRepository $openedFiles,
        private readonly FileTags             $tags,
        private readonly LoggerInterface      $logger,
    ) {
    }

    /**
     * Whether a file only needs another name to be in the folder. A root can have folders on several disks.
     */
    public function isOnTheDiskOf(FileManagerRoot $root, string $path, string $folder): bool
    {
        // lstat(): a link is moved itself, wherever the file it leads to is
        return lstat($root->absolute($path))['dev'] === $this->diskOf($root, $folder);
    }

    /**
     * The number the system gives to the disk of a folder.
     */
    public function diskOf(FileManagerRoot $root, string $folder): int
    {
        return stat($root->absolute($folder))['dev'];
    }

    /**
     * @throws FileManagerException 409 when the name of a file that is moved is in use in the folder
     */
    public function checkName(FileManagerRoot $root, string $path, string $folder): void
    {
        if ($root->isTaken(Path::join($folder, basename($path)))) {
            throw self::nameInUse();
        }
    }

    /**
     * @throws FileManagerException 409 when the server cannot write in the folder, or it has no room for $size bytes
     */
    public function checkRoom(FileManagerRoot $root, string $folder, int $size): void
    {
        self::checkWritable($root, $folder);
        if (disk_free_space($root->absolute($folder)) < $size) {
            throw FileManagerException::conflict('There is not enough free space on the disk.');
        }
    }

    /**
     * Moves a file to a folder on the same disk.
     *
     * @param string $fileManager the key of the file manager, for what is remembered about the file
     *
     * @return string its new path
     *
     * @throws FileManagerException why it stays where it is
     */
    public function rename(FileManagerRoot $root, string $fileManager, string $path, string $folder): string
    {
        $newPath = Path::join($folder, basename($path));
        if ($newPath === $path) {
            return $path;
        }
        self::checkWritable($root, Path::getDirectory($path));
        self::checkWritable($root, $folder);
        try {
            $isMoved = $this->take($root, $newPath, static fn () => $root->filesystem()->move($path, $newPath));
        } catch (FilesystemException $e) {
            throw $this->unexpected($e, $path);
        }
        if (!$isMoved) {
            throw self::nameInUse();
        }
        $this->followMove($fileManager, $path, $newPath);

        return $newPath;
    }

    /**
     * Copies a file of a paste, and deletes the original when it is moved.
     *
     * @param \Closure(int): bool $goesOn called before each part of the file, with the bytes copied so far: false stops
     *
     * @return bool false when it was stopped: nothing has changed
     *
     * @throws FileManagerException why it could not be done. 503 when the disk is not there
     */
    public function copy(PasteFilesMessage $paste, string $path, \Closure $goesOn): bool
    {
        // All of it again: the request can be hours old
        $root = new FileManagerRoot($paste->folder);
        $path = $root->entry($path);
        $folder = $root->folder($paste->to);
        // The folder a disk is mounted on is still there without it: the files would go to the disk of the system
        if ($this->diskOf($root, $folder) !== $paste->disk) {
            throw FileManagerException::unavailable(sprintf('The folder "%s" is on another disk now: is its own mounted?', $folder));
        }
        if ($paste->move) {
            $this->checkName($root, $path, $folder);
        }
        $original = $root->absolute($path);
        $source = is_file($original) ? @fopen($original, 'rb') : false;
        if ($source === false) {
            throw FileManagerException::conflict('It is no longer there, or the server cannot read it.');
        }
        // Once: somebody may still be writing it, and what is copied is compared with this at the end
        $before = fstat($source);
        $this->checkRoom($root, $folder, $before['size']);
        try {
            return $this->copyFrom($source, $before, $paste, $root, $path, $folder, $goesOn);
        } catch (FileManagerException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw $this->unexpected($e, $path);
        } finally {
            fclose($source);
        }
    }

    /**
     * Deletes the temporary file that a killed worker left of a paste.
     *
     * @throws FileManagerException
     */
    public function clean(PasteFilesMessage $paste): void
    {
        $root = new FileManagerRoot($paste->folder);
        self::temporary($paste, $root, $root->path($paste->to))->cancel();
    }

    /**
     * Gives something new its name, with a number when the name is in use.
     *
     * @param string                 $path where it goes, in a folder already checked
     * @param \Closure(string): void $put  with its path
     *
     * @return string its path
     */
    public function putNumbered(FileManagerRoot $root, string $path, \Closure $put, bool $isFolder = false): string
    {
        $number = 0;
        do {
            $newPath = self::numbered($path, $number++, $isFolder);
        } while (!$this->take($root, $newPath, static fn () => $put($newPath)));

        return $newPath;
    }

    /**
     * @param resource           $source
     * @param array<string, int> $before what fstat() said of it
     */
    private function copyFrom($source, array $before, PasteFilesMessage $paste, FileManagerRoot $root, string $path, string $folder, \Closure $goesOn): bool
    {
        $size = $before['size'];
        $copy = self::temporary($paste, $root, $folder);
        $target = null;
        $isWhole = false;
        try {
            $copy->start();
            $target = fopen($copy->file(), 'r+b');
            for ($written = 0; $written < $size; $written += $chunk) {
                if (!$goesOn($written)) {
                    return false;
                }
                $chunk = @stream_copy_to_stream($source, $target, min(self::CHUNK, $size - $written));
                if (!$chunk) {
                    // Somebody else may have filled the disk
                    $this->checkRoom($root, $folder, $size - $written);
                    throw new \RuntimeException(error_get_last()['message'] ?? 'The file ended before its size.');
                }
            }
            clearstatcache();
            if (@filesize($copy->file()) !== $size) {
                throw new \RuntimeException('The copy is not whole, or it was deleted.');
            }
            if (self::hasChanged($root->absolute($path), $before)) {
                throw FileManagerException::conflict('It changed while it was being copied.');
            }
            $isWhole = true;
            if ($paste->move) {
                touch($copy->file(), $before['mtime']);
                $this->finishMove($copy, $target, $before, $paste, $root, $path, $folder);

                return true;
            }
            $newPath = $this->putNumbered($root, Path::join($folder, basename($path)), $copy->finish(...));
            $this->follow($path, fn () => $this->tags->copy($paste->fileManager, $path, $newPath));

            return true;
        } finally {
            if (!$isWhole && is_resource($target)) {
                // cancel() does not find it when its folder was renamed meanwhile, and it would keep its room for good
                ftruncate($target, 0);
            }
            $copy->cancel();
        }
    }

    /**
     * @param resource           $target the copy, still open
     * @param array<string, int> $before the original, as it was copied
     */
    private function finishMove(PartialUpload $copy, $target, array $before, PasteFilesMessage $paste, FileManagerRoot $root, string $path, string $folder): void
    {
        $newPath = Path::join($folder, basename($path));
        if (!$this->take($root, $newPath, static fn () => $copy->finish($newPath))) {
            throw self::nameInUse();
        }
        // The system still has part of it in memory only: the original goes once the disk has the content and the name
        if (!fsync($target)) {
            $root->filesystem()->delete($newPath);
            throw new \RuntimeException('The disk did not write the file.');
        }
        // That can take a while: whoever deleted the copy in between still sees the original
        if (fstat($target)['nlink'] === 0) {
            throw FileManagerException::conflict('The copy was deleted meanwhile: the original was not.');
        }
        // One that is gone leaves nothing to delete
        $original = $root->absolute($path);
        if (self::hasChanged($original, $before) && file_exists($original)) {
            throw FileManagerException::conflict('It was copied, but the original has changed meanwhile: it was not deleted.');
        }
        try {
            $root->filesystem()->delete($path);
        } catch (FilesystemException $e) {
            throw new FileManagerException('It was copied, but the server cannot delete the original.', Response::HTTP_CONFLICT, $e);
        }
        $this->followMove($paste->fileManager, $path, $newPath);
    }

    /**
     * @param array<string, int> $before what fstat() said of the file
     */
    private static function hasChanged(string $file, array $before): bool
    {
        clearstatcache();
        $now = @stat($file);

        return $now === false || [$now['ino'], $now['size'], $now['mtime']] !== [$before['ino'], $before['size'], $before['mtime']];
    }

    private function followMove(string $fileManager, string $path, string $newPath): void
    {
        $this->follow($path, function () use ($fileManager, $path, $newPath): void {
            $this->openedFiles->move($fileManager, $path, $newPath);
            $this->tags->move($fileManager, $path, $newPath);
        });
    }

    /**
     * What is remembered about a file follows it. The file is in its place, whatever the database answers.
     *
     * @param \Closure(): void $update
     */
    private function follow(string $path, \Closure $update): void
    {
        try {
            $update();
        } catch (\Throwable $e) {
            $this->logger->warning('What is remembered about the file {path} does not follow it: {error}', ['path' => $path, 'error' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /**
     * Gives a new file its name, unless something else has it.
     *
     * @param \Closure(): void $put
     */
    private function take(FileManagerRoot $root, string $path, \Closure $put): bool
    {
        $lock = $this->lockFactory->createLock($root->lockOf($path));
        $lock->acquire(true);
        try {
            if ($root->isTaken($path)) {
                return false;
            }
            $put();

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * The file of a paste that is being copied: there is one at a time.
     */
    private static function temporary(PasteFilesMessage $paste, FileManagerRoot $root, string $folder): PartialUpload
    {
        return new PartialUpload($root, $root->filesystem(), str_replace('-', '', $paste->id), $folder);
    }

    /**
     * "file.txt", then "file (1).txt"... The dot in the name of a folder is not the one of an extension: "Vol. 1", then
     * "Vol. 1 (1)".
     */
    private static function numbered(string $path, int $number, bool $isFolder): string
    {
        if ($number === 0) {
            return $path;
        }
        $extension = $isFolder ? '' : Path::getExtension($path);

        return $extension === ''
            ? sprintf('%s (%d)', $path, $number)
            : sprintf('%s (%d).%s', substr($path, 0, -strlen(".$extension")), $number, $extension);
    }

    private static function checkWritable(FileManagerRoot $root, string $folder): void
    {
        if (!is_writable($root->absolute($folder))) {
            throw FileManagerException::conflict(sprintf('The server cannot write in the folder "%s".', $folder));
        }
    }

    private static function nameInUse(): FileManagerException
    {
        return FileManagerException::conflict('A file with this name already exists in destination!');
    }

    /**
     * Its message can have the paths of the server: it is for the log.
     */
    private function unexpected(\Throwable $e, string $path): FileManagerException
    {
        $this->logger->error('The file {path} could not be pasted: {error}', ['path' => $path, 'error' => $e->getMessage(), 'exception' => $e]);

        return FileManagerException::conflict('The server could not do it: the reason is in the log of the site.');
    }
}
