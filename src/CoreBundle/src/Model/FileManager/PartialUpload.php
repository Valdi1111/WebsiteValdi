<?php

namespace App\CoreBundle\Model\FileManager;

use App\CoreBundle\Exception\FileManagerException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A large file on its way, sent in parts one after the other: a temporary file in a hidden folder, on the disk of the
 * folder it goes to (folderOn()). A rename puts it in its place at the end. The hidden folder is there only while
 * something is uploaded.
 *
 * Nothing else is kept between two parts: the page names the upload, and each part says where it goes.
 *
 * A file that is copied has one too (FileMover), in the folder it goes to: the folders of a root can be on several disks.
 * An archive that is extracted has a folder in place of the file (ArchiveExtractor).
 */
final readonly class PartialUpload
{
    private const string FOLDER = '/' . FileManagerRoot::UPLOADS_FOLDER;
    private const int ABANDONED_AFTER = 86400;

    private string $path;

    /**
     * @param string $id     chosen by the page, 32 hexadecimal digits
     * @param string $folder where its hidden folder is, checked by FileManagerRoot
     *
     * @throws FileManagerException 400 for another kind of id
     */
    public function __construct(private FileManagerRoot $root, private Filesystem $filesystem, string $id, string $folder = '/')
    {
        if (preg_match('/^[0-9a-f]{32}$/D', $id) !== 1) {
            throw FileManagerException::badRequest('Invalid upload.');
        }
        $this->path = rtrim($folder, '/') . self::FOLDER . '/' . $id;
    }

    /**
     * Where the hidden folder of an upload is: in the highest folder on the disk of $folder that the server can write in.
     * The folders made between two parts are on that disk too, so it is the same for every part.
     *
     * @param string $folder an existing one, checked by FileManagerRoot
     */
    public static function folderOn(FileManagerRoot $root, string $folder): string
    {
        $disk = stat($root->absolute($folder))['dev'];
        while ($folder !== '/') {
            $parent = Path::getDirectory($folder);
            if (stat($root->absolute($parent))['dev'] !== $disk || !is_writable($root->absolute($parent))) {
                break;
            }
            $folder = $parent;
        }

        return $folder;
    }

    /**
     * The temporary file, empty, also when its first part is sent again.
     *
     * @throws FilesystemException
     */
    public function start(): void
    {
        $this->filesystem->write($this->path, '');
    }

    /**
     * The temporary folder of an archive, empty.
     *
     * @throws FilesystemException
     */
    public function startFolder(): void
    {
        $this->filesystem->createDirectory($this->path);
    }

    /**
     * Where the temporary file is on the server.
     */
    public function file(): string
    {
        return $this->root->absolute($this->path);
    }

    /**
     * Writes a part at its place. What is already there from that point on is of a try that failed halfway, or whose
     * answer was lost: the part takes its place.
     *
     * @return int the size of the file so far
     *
     * @throws FileManagerException 409 when the parts before it are not here
     */
    public function append(int $offset, UploadedFile $part): int
    {
        $file = @fopen($this->file(), 'r+b');
        // The try before this one may still be writing
        if ($file === false || !flock($file, LOCK_EX) || fstat($file)['size'] < $offset) {
            throw FileManagerException::conflict('The beginning of this file is no longer here: upload it again.');
        }
        ftruncate($file, $offset);
        fseek($file, $offset);
        $source = fopen($part->getPathname(), 'rb');
        $written = stream_copy_to_stream($source, $file);
        fclose($source);
        fclose($file);
        if ($written !== $part->getSize()) {
            throw new \RuntimeException('The part was not written whole.');
        }

        return $offset + $written;
    }

    /**
     * @param string $path  free, and checked by FileManagerRoot
     * @param string $entry what goes there, when it is only one entry of the temporary folder: "/Saga"
     *
     * @throws FilesystemException
     */
    public function finish(string $path, string $entry = ''): void
    {
        $this->filesystem->move($this->path . $entry, $path);
        $this->removeFolder();
    }

    /**
     * Whether the file is already in its place, with this part as its end.
     *
     * @param string $path checked by FileManagerRoot
     */
    public function isFinished(string $path, int $offset, UploadedFile $part): bool
    {
        $file = $this->root->absolute($path);

        // While the temporary file is there the upload is not over, and the name belongs to another file
        return !file_exists($this->file())
            && is_file($file)
            && filesize($file) === $offset + $part->getSize()
            && file_get_contents($file, offset: $offset) === $part->getContent();
    }

    /**
     * @throws FilesystemException
     */
    public function cancel(): void
    {
        self::delete($this->filesystem, $this->path);
        $this->removeFolder();
    }

    /**
     * Removes the files of the uploads that nobody finished or cancelled: the page was closed. The worker leaves such a
     * file, or a folder, when it is killed.
     *
     * @param string $folder where their hidden folder is
     *
     * @throws FilesystemException
     */
    public static function removeAbandoned(Filesystem $filesystem, string $folder): void
    {
        foreach ($filesystem->listContents(rtrim($folder, '/') . self::FOLDER) as $file) {
            if ($file->lastModified() < time() - self::ABANDONED_AFTER) {
                self::delete($filesystem, $file->path());
            }
        }
    }

    private static function delete(Filesystem $filesystem, string $path): void
    {
        if ($filesystem->directoryExists($path)) {
            $filesystem->deleteDirectory($path);
        } else {
            $filesystem->delete($path);
        }
    }

    /**
     * Fails while other uploads are in it.
     */
    private function removeFolder(): void
    {
        @rmdir(dirname($this->file()));
    }
}
