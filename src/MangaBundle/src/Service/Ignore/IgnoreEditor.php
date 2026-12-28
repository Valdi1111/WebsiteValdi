<?php

namespace App\MangaBundle\Service\Ignore;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\Ignore\IgnoreFile;
use App\MangaBundle\Model\Ignore\IgnoreRules;
use App\MangaBundle\Model\MangaFile;
use App\MangaBundle\Service\MangaFolder;
use League\Flysystem\FilesystemException;
use Symfony\Component\Lock\LockFactory;

/**
 * Writes the .mangaignore files of a library: "Ignore" and "Restore". They are the only source of what is ignored, so
 * nothing is written in the database here.
 *
 * What is inside a series goes in the file of the folder of the series, and a series in the one of the folder of the
 * library. The paths are from the folder of the library.
 */
class IgnoreEditor
{
    public function __construct(
        private readonly MangaFolder $folder,
        private readonly LockFactory $lockFactory,
    ) {
    }

    /**
     * @param list<string> $paths of files and folders that are there
     *
     * @throws MangaException when a file cannot be written: none is then
     */
    public function ignore(Library $library, array $paths): void
    {
        $this->edit($library, static function (string $root, array $files) use ($paths): array {
            $names = [];
            foreach ($paths as $path) {
                if (preg_match('/[\r\n]/', $path) === 1) {
                    throw MangaException::unreadable(sprintf('"%s" has a line break in its name: no rule can say it.', $path));
                }
                [$folder, $name] = str_contains($path, '/') ? explode('/', $path, 2) : ['', $path];
                $names[$folder][$name] = is_dir($root . '/' . $path);
            }
            foreach ($names as $folder => $folders) {
                $file = IgnoreRules::read($root, (string) $folder);
                // An empty one ignores all of it already, and one line would bring back the rest
                $files[$folder] = $file?->isEmpty() ? $file : ($file ?? new IgnoreFile(''))->ignore($folders);
            }

            return $files;
        });
    }

    /**
     * @param list<string> $paths as IgnoredItems gives them. The ones that are not there, or not ignored, are left out
     *
     * @return list<string> the paths that are no longer ignored
     *
     * @throws MangaException when a rule cannot be undone here: no file is written then
     */
    public function restore(Library $library, array $paths): array
    {
        $restored = [];
        $this->edit($library, function (string $root, array $files) use ($paths, &$restored): array {
            foreach (array_unique($paths) as $path) {
                if (MangaFolder::contains($root, $path) && !MangaFile::isHidden($path) && $this->restoreOne($root, $path, $files)) {
                    $restored[] = $path;
                }
            }

            return $files;
        });

        return $restored;
    }

    /**
     * Goes down to the path, since a rule can be in the file of any folder above it.
     *
     * @param array<string, ?IgnoreFile> $files the ones read until now, with their changes
     *
     * @return bool false when nothing ignores it
     */
    private function restoreOne(string $root, string $path, array &$files): bool
    {
        $ignored = false;
        $folders = [''];
        self::load($root, '', $files);
        $entry = '';
        foreach (explode('/', $path) as $name) {
            $entry = ltrim($entry . '/' . $name, '/');
            $isFolder = is_dir($root . '/' . $entry);
            foreach ($folders as $folder) {
                $below = $folder === '' ? $entry : substr($entry, strlen($folder) + 1);
                $rule = $files[$folder]?->match($below, $isFolder);
                if ($rule === null) {
                    continue;
                }
                if ($entry !== $path) {
                    throw MangaException::unreadable(sprintf('"%s" is in "%s", which the rule "%s" of "%s" ignores: restore that folder first.', $path, $entry, $rule, self::name($folder)));
                }
                $files[$folder] = $files[$folder]->restore($below, $isFolder);
                if ($files[$folder]->match($below, $isFolder) !== null || ($isFolder && self::hidesAll($root, $entry, $below, $files[$folder]))) {
                    throw MangaException::unreadable(sprintf('The rule "%s" of "%s" ignores "%s" and what is inside: change it in the file.', $rule, self::name($folder), $entry));
                }
                $ignored = true;
            }
            if ($isFolder) {
                self::load($root, $entry, $files);
                $folders[] = $entry;
            }
        }

        return $ignored;
    }

    /**
     * @param array<string, ?IgnoreFile> $files
     */
    private static function load(string $root, string $folder, array &$files): void
    {
        if (array_key_exists($folder, $files)) {
            return;
        }
        $files[$folder] = IgnoreRules::read($root, $folder);
        if ($files[$folder]?->isEmpty()) {
            throw MangaException::unreadable(sprintf('"%s" is empty, so its whole folder is ignored: delete the file to bring it back.', self::name($folder)));
        }
    }

    /**
     * Whether a file still ignores each thing inside a folder, as the rule "*" does.
     *
     * @param string $path  the folder, from the one of the library
     * @param string $below the same, from the one of the file
     */
    private static function hidesAll(string $root, string $path, string $below, IgnoreFile $file): bool
    {
        $inside = [];
        $entries = new \RecursiveDirectoryIterator($root . '/' . $path, \FilesystemIterator::SKIP_DOTS);
        foreach ($entries as $entry) {
            $isFolder = $entries->hasChildren();
            if (!MangaFile::isHidden($entry->getFilename()) && ($isFolder || MangaFile::isArchive($entry->getFilename()))) {
                $inside[] = $file->match($below . '/' . $entry->getFilename(), $isFolder) !== null;
            }
        }

        return $inside !== [] && !in_array(false, $inside, true);
    }

    /**
     * @param callable(string, array<string, ?IgnoreFile>): array<string, ?IgnoreFile> $change takes the real folder of
     *        the library, and gives the files by the folder they are in
     */
    private function edit(Library $library, callable $change): void
    {
        clearstatcache(true);
        $root = $this->folder->getRoot($library);
        $lock = $this->lockFactory->createLock('manga_ignore_' . hash('xxh128', $root));
        $lock->acquire(true);
        try {
            $files = array_filter(
                $change($root, []),
                static fn (?IgnoreFile $file, string|int $folder): bool => $file !== null && $file->content !== IgnoreRules::read($root, (string) $folder)?->content,
                ARRAY_FILTER_USE_BOTH,
            );
            foreach (array_keys($files) as $folder) {
                $path = rtrim($root . '/' . $folder, '/');
                if (!is_writable($path) || is_link($path . '/' . IgnoreFile::NAME)) {
                    throw self::notWritable((string) $folder);
                }
            }
            foreach ($files as $folder => $file) {
                $this->write($library, (string) $folder, $file);
            }
        } finally {
            $lock->release();
        }
    }

    private function write(Library $library, string $folder, IgnoreFile $file): void
    {
        $filesystem = $this->folder->getFilesystem($library);
        $path = self::name($folder);
        try {
            if ($file->isEmpty()) {
                // Left there, it would ignore the whole folder
                $filesystem->delete($path);

                return;
            }
            // Never half written, which a scan could read
            $filesystem->write($path . '.new', $file->content);
            $filesystem->move($path . '.new', $path);
        } catch (FilesystemException $e) {
            throw self::notWritable($folder, $e);
        }
    }

    private static function notWritable(string $folder, ?\Throwable $previous = null): MangaException
    {
        return MangaException::unreadable(sprintf('The site cannot write the file "%s": it needs the permission to write in its folder.', self::name($folder)), $previous);
    }

    private static function name(string $folder): string
    {
        return ltrim($folder . '/' . IgnoreFile::NAME, '/');
    }
}
