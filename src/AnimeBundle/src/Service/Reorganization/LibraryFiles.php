<?php

namespace App\AnimeBundle\Service\Reorganization;

use App\AnimeBundle\Exception\ReorganizationFileException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;

/**
 * File primitives of the season folder reorganization, on paths relative to ANIME_BASE_FOLDER.
 *
 * Moves never overwrite: a move is link() (which fails when the destination exists) followed by unlink() of the
 * source. Files are identified by device + inode, which survive link() and rename(): the recovery uses them to find
 * where each file is after a crash.
 *
 * Flysystem (AnimeStorage::move()) is not used here: its move is rename(), which silently overwrites, and it creates
 * missing folders. The folders a season folder operation needs are created here one by one (createFolder()), so that
 * the journal knows each of them and an undo can remove them again.
 */
readonly class LibraryFiles
{
    public function __construct(
        #[Autowire(param: 'anime.base_folder')]
        private string $baseFolder,
    ) {
    }

    public function absolute(string $folder, string $name): string
    {
        return Path::join($this->baseFolder, $folder, $name);
    }

    public function isDirectory(string $folder): bool
    {
        return is_dir(Path::join($this->baseFolder, $folder));
    }

    /** Permissions of the folders created here: the ones Flysystem gives (AnimeStorage), whatever the umask */
    public const int FOLDER_MODE = 02775;

    /**
     * The folders missing on the way to $folder, top-down: for "/Show/Stagione 2" with no "/Show", both. Empty when
     * $folder exists. A path component that exists but is not a folder (a file, a broken link) stops the walk: see
     * blockingComponent().
     *
     * @param string $folder normalized ("/Show/Stagione 2")
     * @return list<string>
     */
    public function missingFolders(string $folder): array
    {
        $missing = [];
        $current = $folder;
        while ($current !== '/' && $current !== '' && !$this->isDirectory($current) && !$this->entryExists($current)) {
            array_unshift($missing, $current);
            $current = Path::getDirectory($current);
        }

        return $missing;
    }

    /**
     * The first component of $folder that exists but is not a folder (a file, a link to a file, a broken link), or null
     */
    public function blockingComponent(string $folder): ?string
    {
        $path = '';
        foreach (explode('/', trim($folder, '/')) as $segment) {
            $path .= '/' . $segment;
            if ($this->isDirectory($path)) {
                continue;
            }

            return $this->entryExists($path) ? $path : null;
        }

        return null;
    }

    /**
     * Whether the existing folder $folder is inside the library once links are resolved: a folder reached through a
     * symbolic link may lie outside it, and creating folders there would write outside the library.
     */
    public function isInsideLibrary(string $folder): bool
    {
        $root = realpath($this->baseFolder);
        $real = realpath(Path::join($this->baseFolder, $folder));

        return $root !== false && $real !== false && ($real === $root || str_starts_with($real, $root . '/'));
    }

    /**
     * Another entry of the parent folder whose name differs from the last segment of $folder only by case or accents
     * ("Pokemon" / "Pokémon"), or null: the database collation ignores both, the filesystem does not, so for the disk
     * they are two series.
     */
    public function caseVariantOf(string $folder): ?string
    {
        $parent = Path::getDirectory($folder);
        $name = substr($folder, strrpos($folder, '/') + 1);
        $key = self::looseName($name);
        foreach (@scandir(Path::join($this->baseFolder, $parent)) ?: [] as $entry) {
            if ($entry !== $name && self::looseName($entry) === $key) {
                return Path::join($parent, $entry);
            }
        }

        return null;
    }

    /**
     * Lower case, without accents (decomposed, then the combining marks dropped)
     */
    private static function looseName(string $name): string
    {
        $decomposed = \Normalizer::normalize($name, \Normalizer::FORM_D);

        return mb_strtolower((string) preg_replace('/\p{Mn}+/u', '', $decomposed === false ? $name : $decomposed));
    }

    /**
     * Inode of the folder $folder (not following a link), or null when it is not a folder
     */
    public function folderInode(string $folder): ?int
    {
        $path = Path::join($this->baseFolder, $folder);
        clearstatcache(true, $path);
        $stat = @lstat($path);

        return $stat !== false && is_dir($path) && !is_link($path) ? $stat['ino'] : null;
    }

    /**
     * Create one folder (its parent must exist), with FOLDER_MODE.
     *
     * @throws ReorganizationFileException when it cannot be created (also when something already has its name)
     */
    public function createFolder(string $folder): void
    {
        $path = Path::join($this->baseFolder, $folder);
        if (!@mkdir($path)) {
            $error = error_get_last()['message'] ?? 'unknown error';
            throw new ReorganizationFileException(sprintf('Cannot create the folder %s: %s', $path, $error));
        }
        if (!@chmod($path, self::FOLDER_MODE)) {
            $error = error_get_last()['message'] ?? 'unknown error';
            throw new ReorganizationFileException(sprintf('The folder %s was created, but its permissions could not be set: %s', $path, $error));
        }
    }

    /**
     * Remove a folder created by an operation that is being undone, only when it is empty.
     *
     * @return string|null why it was left (not empty, or another error); null when removed or already gone
     */
    public function removeEmptyFolder(string $folder): ?string
    {
        $path = Path::join($this->baseFolder, $folder);
        clearstatcache(true, $path);
        if (!is_dir($path) || is_link($path)) {
            return null;
        }
        if (!@rmdir($path)) {
            $error = error_get_last()['message'] ?? 'unknown error';

            return sprintf('The folder %s created by the operation was left: %s', $path, $error);
        }

        return null;
    }

    /**
     * Write a folder's entries to disk (fsync of the folder): for an operation that only creates folders, which has no
     * moved file to sync (see sync()).
     *
     * @throws ReorganizationFileException
     */
    public function syncFolder(string $folder): void
    {
        $path = Path::join($this->baseFolder, $folder);
        $handle = @fopen($path, 'r');
        if ($handle === false || !@fsync($handle)) {
            $error = error_get_last()['message'] ?? 'unknown error';
            if ($handle !== false) {
                fclose($handle);
            }
            throw new ReorganizationFileException(sprintf('Cannot write the folder %s to disk: %s', $path, $error));
        }
        fclose($handle);
    }

    private function entryExists(string $folder): bool
    {
        $path = Path::join($this->baseFolder, $folder);
        clearstatcache(true, $path);

        return @lstat($path) !== false;
    }

    public function exists(string $folder, string $name): bool
    {
        $path = $this->absolute($folder, $name);

        return is_file($path) || is_link($path);
    }

    /**
     * @return array{dev: int, ino: int, size: int, mtime: int, nlink: int}|null
     */
    public function stat(string $folder, string $name): ?array
    {
        clearstatcache(true, $this->absolute($folder, $name));
        $stat = @lstat($this->absolute($folder, $name));
        if ($stat === false) {
            return null;
        }

        return ['dev' => $stat['dev'], 'ino' => $stat['ino'], 'size' => $stat['size'], 'mtime' => $stat['mtime'], 'nlink' => $stat['nlink']];
    }

    /**
     * Names in $folder starting with $prefix (for yt-dlp fragment files like "<file>.part-Frag12").
     *
     * @return list<string>
     */
    public function namesStartingWith(string $folder, string $prefix): array
    {
        $directory = Path::join($this->baseFolder, $folder);
        if (!is_dir($directory)) {
            return [];
        }

        $names = [];
        foreach (scandir($directory) ?: [] as $name) {
            if (str_starts_with($name, $prefix)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Content of a small text file ($maxBytes at most) as UTF-8, or null when it does not exist, is not a regular file
     * or is a symbolic link.
     *
     * Bytes that are not UTF-8 (a file written in another encoding, or a cut in the middle of a character at $maxBytes)
     * become "?": the content is shown in the pages and sent as JSON, which refuses invalid UTF-8.
     */
    public function read(string $folder, string $name, int $maxBytes = 65536): ?string
    {
        $path = $this->absolute($folder, $name);
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $content = @file_get_contents($path, false, null, 0, $maxBytes);
        if ($content === false) {
            return null;
        }

        return mb_check_encoding($content, 'UTF-8') ? $content : mb_scrub($content, 'UTF-8');
    }

    /**
     * Write a new file; fails when it already exists (never overwrites).
     *
     * @throws ReorganizationFileException
     */
    public function create(string $folder, string $name, string $content): void
    {
        $path = $this->absolute($folder, $name);
        $handle = @fopen($path, 'x');
        if ($handle === false || @fwrite($handle, $content) !== strlen($content)) {
            $error = error_get_last()['message'] ?? 'unknown error';
            if ($handle !== false) {
                fclose($handle);
                @unlink($path);
            }
            throw new ReorganizationFileException(sprintf('Cannot create %s: %s', $path, $error));
        }
        fclose($handle);
    }

    /**
     * Replace a file on purpose: the new content is written to a temporary name, then renamed over the file.
     *
     * @throws ReorganizationFileException
     */
    public function replace(string $folder, string $name, string $content, string $temporaryName): void
    {
        $this->create($folder, $temporaryName, $content);
        if (!@rename($this->absolute($folder, $temporaryName), $this->absolute($folder, $name))) {
            $error = error_get_last()['message'] ?? 'unknown error';
            @unlink($this->absolute($folder, $temporaryName));
            throw new ReorganizationFileException(sprintf('Cannot replace %s: %s', $this->absolute($folder, $name), $error));
        }
    }

    /**
     * Create $toFolder/$toName as a second name of $fromFolder/$fromName. Fails when the destination exists.
     *
     * @throws ReorganizationFileException
     */
    public function link(string $fromFolder, string $fromName, string $toFolder, string $toName): void
    {
        $from = $this->absolute($fromFolder, $fromName);
        $to = $this->absolute($toFolder, $toName);

        if (!@link($from, $to)) {
            $error = error_get_last()['message'] ?? 'unknown error';
            throw new ReorganizationFileException(sprintf('Cannot link %s to %s: %s', $from, $to, $error));
        }
    }

    /**
     * @throws ReorganizationFileException
     */
    public function unlink(string $folder, string $name): void
    {
        $path = $this->absolute($folder, $name);
        if (!@unlink($path)) {
            $error = error_get_last()['message'] ?? 'unknown error';
            throw new ReorganizationFileException(sprintf('Cannot remove %s: %s', $path, $error));
        }
    }

    /**
     * Write to disk what the filesystem still holds in memory: fsync() of one file commits the running ext4 journal
     * transaction, which includes the renames done so far. Called before the records are saved, so that a power
     * loss cannot leave the database pointing at names the disk never stored.
     *
     * @throws ReorganizationFileException
     */
    public function sync(string $folder, string $name): void
    {
        $path = $this->absolute($folder, $name);
        $handle = @fopen($path, 'r');
        if ($handle === false || !@fsync($handle)) {
            $error = error_get_last()['message'] ?? 'unknown error';
            if ($handle !== false) {
                fclose($handle);
            }
            throw new ReorganizationFileException(sprintf('Cannot write %s to disk: %s', $path, $error));
        }
        fclose($handle);
    }

    /**
     * Move without ever overwriting: link the destination, then remove the source.
     *
     * @throws ReorganizationFileException
     */
    public function move(string $fromFolder, string $fromName, string $toFolder, string $toName): void
    {
        $this->link($fromFolder, $fromName, $toFolder, $toName);
        $this->unlink($fromFolder, $fromName);
    }
}
