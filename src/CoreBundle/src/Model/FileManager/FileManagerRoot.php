<?php

namespace App\CoreBundle\Model\FileManager;

use App\CoreBundle\Exception\FileManagerException;

/**
 * The folder a file manager works in, and the one place that turns a path or a name sent by the client into a path
 * inside that folder: every action of FileManagerTrait, read or write, goes through it.
 *
 * Its paths are relative to the root and always look like "/" or "/a/b", whatever form the client used ("", "a/b/").
 * Symbolic links are followed only while they stay inside the root (which may be a link itself): a path that goes
 * through a link leading outside, or through a broken one, does not exist for the file manager.
 */
final readonly class FileManagerRoot
{
    private string $folder;
    private string $realFolder;

    /**
     * @throws FileManagerException 503 when the folder does not exist: it is never created here, since a folder made
     *                              again under an unmounted disk would take the next files
     */
    public function __construct(string $folder)
    {
        // PHP keeps resolved paths for two minutes, also between requests: links are checked as they are now
        clearstatcache(true);
        $realFolder = realpath($folder);
        if ($folder === '' || $realFolder === false || !is_dir($realFolder)) {
            throw FileManagerException::unavailable('The folder of this file manager does not exist: is its disk mounted?');
        }
        $this->folder = rtrim($folder, '/');
        $this->realFolder = rtrim($realFolder, '/');
    }

    /**
     * A path sent by the client, which may be the root and may not exist yet.
     *
     * @throws FileManagerException 400 when it is not a plain path, 404 when it leads outside the root
     */
    public function path(string $clientPath): string
    {
        if (str_contains($clientPath, '\\') || str_contains($clientPath, "\0") || strlen($clientPath) >= PHP_MAXPATHLEN) {
            throw FileManagerException::badRequest('Invalid path.');
        }
        $segments = array_filter(explode('/', $clientPath), static fn (string $segment): bool => $segment !== '');
        // Only whole ".." / "." segments: "I see.. Dragon summoning.epub" is a legitimate name
        if (in_array('..', $segments, true) || in_array('.', $segments, true)) {
            throw FileManagerException::badRequest('Invalid path: "." and ".." are not allowed.');
        }
        $path = '/' . implode('/', $segments);
        $this->assertInside($path);

        return $path;
    }

    /**
     * A path sent by the client, of something that is renamed, moved, copied or deleted: never the root.
     *
     * @throws FileManagerException
     */
    public function entry(string $clientPath): string
    {
        $path = $this->path($clientPath);
        if ($path === '/') {
            throw FileManagerException::badRequest('The root folder cannot be changed.');
        }

        return $path;
    }

    /**
     * A path sent by the client, of an existing folder.
     *
     * @throws FileManagerException
     */
    public function folder(string $clientPath): string
    {
        $path = $this->path($clientPath);
        if (!is_dir($this->absolute($path))) {
            throw FileManagerException::notFound('Folder not found!');
        }

        return $path;
    }

    /**
     * The path of $name, a single name sent by the client, inside a folder already checked.
     *
     * @throws FileManagerException
     */
    public function child(string $folder, string $name): string
    {
        if (trim($name) === '' || $name === '.' || $name === '..' || str_contains($name, '/')) {
            throw FileManagerException::badRequest('Invalid name.');
        }

        return $this->path($folder . '/' . $name);
    }

    /**
     * The path of an uploaded file inside a folder already checked: its name, with its sub-folders when a whole
     * folder is uploaded ("Saga/Volume 1/book.epub").
     *
     * @throws FileManagerException
     */
    public function descendant(string $folder, string $relativePath): string
    {
        if (trim($relativePath) === '' || str_ends_with($relativePath, '/')) {
            throw FileManagerException::badRequest('Invalid file name.');
        }

        return $this->path($folder . '/' . $relativePath);
    }

    public function absolute(string $path): string
    {
        return $this->folder . $path;
    }

    /**
     * Whether a name is taken, also by a folder or by a link that leads nowhere: writing there would follow the link.
     */
    public function isTaken(string $path): bool
    {
        return file_exists($this->absolute($path)) || is_link($this->absolute($path));
    }

    public function isLink(string $path): bool
    {
        return is_link($this->absolute($path));
    }

    /**
     * Whether an entry of a listing is shown: everything but the links that lead outside the root and the broken
     * ones. Only links are resolved, so that a long listing costs one lstat() per entry.
     */
    public function shows(\SplFileInfo $entry): bool
    {
        if (!$entry->isLink()) {
            return true;
        }
        $target = realpath($entry->getPathname());

        return $target !== false && $this->contains($target);
    }

    private function contains(string $realPath): bool
    {
        return $realPath === $this->realFolder || str_starts_with($realPath, $this->realFolder . '/');
    }

    /**
     * Checks where a path really is, or, when it does not exist yet, the nearest of its folders that does.
     *
     * @throws FileManagerException
     */
    private function assertInside(string $path): void
    {
        $location = $this->absolute($path);
        // A broken link is not "missing": creating a file there would create the target of the link
        while (($real = realpath($location)) === false && !is_link($location)) {
            $location = dirname($location);
        }
        if ($real === false || !$this->contains($real)) {
            throw FileManagerException::notFound('File or folder not found!');
        }
    }
}
