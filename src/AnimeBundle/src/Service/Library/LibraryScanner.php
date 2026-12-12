<?php

namespace App\AnimeBundle\Service\Library;

use App\AnimeBundle\Model\Library\LibraryEntry;
use App\AnimeBundle\Model\Library\LibraryFileStatus;
use App\AnimeBundle\Model\Library\LibraryListing;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;

/**
 * Read-only access to the anime library for the library check: whether the disk is there, one walk of the whole
 * library, and the status of a download's file. Paths are relative to ANIME_BASE_FOLDER ("/Show/Stagione 1").
 */
class LibraryScanner
{
    /** Extensions of the video files the library check looks at (candidates, files with no record) */
    public const array VIDEO_EXTENSIONS = ['mp4', 'mkv', 'avi', 'webm'];
    public function __construct(
        #[Autowire(param: 'anime.base_folder')]
        private readonly string $baseFolder,
        #[Autowire(param: 'anime.temp_folder')]
        private readonly string $tempFolder,
    ) {
    }

    /**
     * Why the library cannot be checked, or null when it can.
     *
     * An unmounted disk leaves an empty mount point: an empty library is refused too, otherwise every file would be
     * reported as missing.
     */
    public function unreachableReason(): ?string
    {
        if (!is_dir($this->baseFolder) || !is_readable($this->baseFolder)) {
            return sprintf('The library folder %s does not exist or cannot be read: is the disk mounted?', $this->baseFolder);
        }
        $names = @scandir($this->baseFolder);
        if ($names === false || array_diff($names, ['.', '..']) === []) {
            return sprintf('The library folder %s is empty: is the disk mounted?', $this->baseFolder);
        }
        if (!is_dir(Path::join($this->baseFolder, $this->tempFolder))) {
            return sprintf('The temp folder %s does not exist in the library %s.', $this->tempFolder, $this->baseFolder);
        }

        return null;
    }

    /**
     * Walk the whole library once.
     *
     * Symbolic links are listed (a record may point to one) but never followed, except the library folder itself;
     * folders whose name starts with a dot are skipped; folders that cannot be read are left out.
     */
    public function scan(): LibraryListing
    {
        $folders = [];
        $pending = ['/'];
        while ($pending !== []) {
            $folder = array_pop($pending);
            $entries = $this->readFolder($folder, $subfolders);
            if ($entries === null) {
                continue;
            }
            $folders[$folder] = $entries;
            foreach ($subfolders as $name) {
                $pending[] = $folder === '/' ? '/' . $name : $folder . '/' . $name;
            }
        }

        return new LibraryListing($folders);
    }

    /**
     * Names of one folder (directories excluded), or null when it does not exist or cannot be read.
     *
     * @return array<string, LibraryEntry>|null
     */
    public function listFolder(string $folder): ?array
    {
        return $this->readFolder(self::normalizeFolder($folder), $subfolders);
    }

    /**
     * Names of the subfolders of one folder, as scan() walks them (no hidden folder, no symbolic link), in natural
     * order; null when the folder does not exist or cannot be read.
     *
     * @return list<string>|null
     */
    public function listSubfolders(string $folder): ?array
    {
        if ($this->readFolder(self::normalizeFolder($folder), $subfolders) === null) {
            return null;
        }
        $subfolders = array_map('strval', $subfolders);
        natcasesort($subfolders);

        return array_values($subfolders);
    }

    /**
     * The library folder with its symbolic links resolved (a base folder that is itself a link is followed), or as
     * configured when it does not exist.
     */
    private function root(): string
    {
        return realpath($this->baseFolder) ?: $this->baseFolder;
    }

    /**
     * Whether a folder resolves inside the library: no symbolic link along the path leads outside of it.
     */
    public function isInsideLibrary(string $folder): bool
    {
        $root = realpath($this->baseFolder);
        $real = realpath(Path::join($this->baseFolder, self::normalizeFolder($folder)));

        return $root !== false && $real !== false && ($real === $root || str_starts_with($real, $root . '/'));
    }

    /**
     * Status of the file $file of the download $id, given the names of its folder (null: the folder does not exist).
     *
     * @param array<string, LibraryEntry>|null $entries
     */
    public function fileStatus(?array $entries, int $id, string $file): LibraryFileStatus
    {
        if ($entries === null) {
            return LibraryFileStatus::missing;
        }
        if (isset($entries[$file])) {
            return LibraryFileStatus::present;
        }
        foreach (EpisodeDownloadManager::partialNamesOf($id, $file) as $name) {
            if (isset($entries[$name])) {
                return LibraryFileStatus::partial;
            }
        }
        // yt-dlp fragments of a fragmented download, also of a redownload
        $prefixes = [$file . '.part-Frag', EpisodeDownloadManager::redownloadNameOf($id, $file) . '.part-Frag'];
        foreach (array_keys($entries) as $name) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with((string) $name, $prefix)) {
                    return LibraryFileStatus::partial;
                }
            }
        }

        return LibraryFileStatus::missing;
    }

    /**
     * Whether a name is a video file the library check looks at: a video extension, not hidden.
     */
    public static function isVideoName(string $name): bool
    {
        return !str_starts_with($name, '.') && in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::VIDEO_EXTENSIONS, true);
    }

    public function getTempFolder(): string
    {
        return self::normalizeFolder($this->tempFolder);
    }

    /**
     * The folder notation of the records and season folders: leading slash, no trailing one ("/" for the root).
     */
    public static function normalizeFolder(string $folder): string
    {
        $folder = Path::canonicalize('/' . trim($folder));

        return $folder === '' ? '/' : $folder;
    }

    /**
     * @param list<string>|null $subfolders set to the names of the subfolders to walk
     * @return array<string, LibraryEntry>|null
     */
    private function readFolder(string $folder, ?array &$subfolders): ?array
    {
        $subfolders = [];
        $directory = Path::join($this->root(), $folder);
        // A symbolic link to a folder inside the library is never followed (the library root itself is resolved)
        if (!is_dir($directory) || ($folder !== '/' && is_link($directory))) {
            return null;
        }
        $names = @scandir($directory);
        if ($names === false) {
            return null;
        }

        $entries = [];
        foreach ($names as $name) {
            $name = (string) $name;
            if ($name === '.' || $name === '..') {
                continue;
            }
            $stat = @lstat($directory . '/' . $name);
            if ($stat === false) {
                continue;
            }
            $type = $stat['mode'] & 0170000;
            if ($type === 0040000) {
                // A directory: walked unless hidden
                if (!str_starts_with($name, '.')) {
                    $subfolders[] = $name;
                }
                continue;
            }
            $entries[$name] = new LibraryEntry($type === 0120000, (int) $stat['size'], (int) $stat['mtime']);
        }

        return $entries;
    }
}
