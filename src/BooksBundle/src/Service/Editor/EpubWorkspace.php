<?php

namespace App\BooksBundle\Service\Editor;

use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The folders of the editor's working copies: `{share_dir}/books-editor/{bookId}/content`, outside the library (no
 * extra files in the shared folder, Samba or Plex), kept across deploys.
 *
 * Extraction is defensive, since an .epub is a zip from anywhere:
 * - every entry name is checked (UTF-8, no absolute path, no "." or ".." segment, no backslash, no NUL, no empty
 *   segment, no duplicate, no file and folder with the same name);
 * - zip-encrypted entries are refused;
 * - the number of entries and the total extracted size are capped, and an entry is never written beyond the size
 *   its header declares (a zip bomb stops there);
 * - the entries are first extracted into a temporary folder, renamed into place only when everything went well.
 */
class EpubWorkspace
{
    public const int MAX_ENTRIES = 10000;
    public const int MAX_TOTAL_BYTES = 1024 * 1024 * 1024;

    /** What nameProblem() finds wrong with a name */
    public const string NAME_EMPTY_OR_LONG = 'empty_or_long';
    public const string NAME_NOT_UTF8 = 'not_utf8';
    public const string NAME_UNSAFE = 'unsafe';
    private const int MAX_NAME_BYTES = 1024;
    private const int MAX_SEGMENT_BYTES = 255;

    private readonly Filesystem $filesystem;

    public function __construct(
        #[Autowire('%kernel.share_dir%/books-editor')]
        private readonly string $rootDir,
        ?Filesystem             $filesystem = null,
        private readonly int    $maxEntries = self::MAX_ENTRIES,
        private readonly int    $maxTotalBytes = self::MAX_TOTAL_BYTES,
    ) {
        $this->filesystem = $filesystem ?? new Filesystem();
    }

    /**
     * Folder of the working copy of a book (its entries), without a trailing slash.
     */
    public function getContentDir(int $bookId): string
    {
        return $this->getBookDir($bookId) . '/content';
    }

    public function exists(int $bookId): bool
    {
        return is_dir($this->getContentDir($bookId));
    }

    /**
     * The existing working copy of a book, with the entries and the removed names recorded by its session.
     *
     * @param list<array{name: string, sha1: string, size: int, original?: string}> $entries
     * @param list<string>                                                       $removed
     */
    public function open(int $bookId, array $entries, array $removed = []): EpubWorkingCopy
    {
        return new EpubWorkingCopy($this->getContentDir($bookId), $entries, $removed);
    }

    /**
     * At most this many entries in a working copy: an extraction refuses more, and so do the files added in the
     * editor (a book saved with more could not be opened again).
     */
    public function getMaxEntries(): int
    {
        return $this->maxEntries;
    }

    /**
     * At most this many bytes in a working copy, as for the entries.
     */
    public function getMaxTotalBytes(): int
    {
        return $this->maxTotalBytes;
    }

    /**
     * Extracts an .epub into a new working copy of the book (an older one is removed first).
     *
     * @throws EpubReadException when the file is not a readable zip
     * @throws EditorException   when an entry name is unsafe, an entry is encrypted, or the book is too large
     */
    public function extract(string $epubPath, int $bookId): EpubWorkingCopy
    {
        $zip = new \ZipArchive();
        $result = $zip->open($epubPath, \ZipArchive::RDONLY);
        if ($result !== true) {
            throw new EpubReadException(sprintf('The file is not a readable zip archive (code %d).', $result));
        }

        $bookDir = $this->getBookDir($bookId);
        $temporary = $bookDir . '/content.extracting';
        $this->filesystem->remove($temporary);
        $this->filesystem->mkdir($temporary, 0775);

        try {
            $entries = $this->extractEntries($zip, $temporary);
        } catch (\Throwable $e) {
            $this->filesystem->remove($temporary);
            throw $e;
        } finally {
            $zip->close();
        }

        $content = $this->getContentDir($bookId);
        $this->filesystem->remove($content);
        $this->filesystem->rename($temporary, $content);

        return new EpubWorkingCopy($content, $entries);
    }

    /**
     * Removes the working copy of a book (nothing happens when it has none).
     */
    public function remove(int $bookId): void
    {
        $this->filesystem->remove($this->getBookDir($bookId));
    }

    /**
     * Fingerprint of an .epub: tells whether it changed since it was extracted or saved. Without $withSha1 the sha1
     * is an empty string (a quick look: size and mtime only).
     *
     * @return array{size: int, mtime: int, sha1: string}
     */
    public static function fingerprint(string $epubPath, bool $withSha1 = true): array
    {
        clearstatcache(true, $epubPath);
        $size = filesize($epubPath);
        $mtime = filemtime($epubPath);
        $sha1 = $withSha1 ? sha1_file($epubPath) : '';
        if ($size === false || $mtime === false || $sha1 === false) {
            throw new EpubReadException('The file cannot be read.');
        }

        return ['size' => $size, 'mtime' => $mtime, 'sha1' => $sha1];
    }

    /**
     * Checks an entry name of the zip; directory entries (ending with "/") are not files and return null.
     *
     * @throws EditorException when the name could not be extracted safely
     */
    public static function checkEntryName(string $name): ?string
    {
        if (str_ends_with($name, '/')) {
            $name = rtrim($name, '/');
            if ($name === '') {
                return null;
            }
            self::checkEntryName($name . '/x');

            return null;
        }
        $problem = self::nameProblem($name);
        if ($problem === null) {
            return $name;
        }

        throw new EditorException(match ($problem) {
            self::NAME_EMPTY_OR_LONG => 'The EPUB has an entry with an empty or too long name.',
            self::NAME_NOT_UTF8 => sprintf('The EPUB has an entry whose name is not UTF-8 ("%s").', mb_convert_encoding($name, 'UTF-8', 'UTF-8')),
            default => sprintf('The EPUB has an entry with an unsafe name ("%s").', $name),
        });
    }

    /**
     * What is wrong with a file name inside the working copy, or null when it can be written there safely: the rules
     * of the extraction, shared with the names the editor gets from the user (a new file, a rename). One of the
     * NAME_* constants: empty or too long (1024 bytes, 255 per segment), not UTF-8, unsafe (absolute, a drive letter,
     * a backslash, NUL, an empty, "." or ".." segment).
     */
    public static function nameProblem(string $name): ?string
    {
        if ($name === '' || strlen($name) > self::MAX_NAME_BYTES) {
            return self::NAME_EMPTY_OR_LONG;
        }
        if (!mb_check_encoding($name, 'UTF-8')) {
            return self::NAME_NOT_UTF8;
        }
        if (str_contains($name, "\0") || str_contains($name, '\\') || str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name)) {
            return self::NAME_UNSAFE;
        }
        foreach (explode('/', $name) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return self::NAME_UNSAFE;
            }
            if (strlen($segment) > self::MAX_SEGMENT_BYTES) {
                return self::NAME_EMPTY_OR_LONG;
            }
        }

        return null;
    }

    /**
     * The name a new entry would clash with on disk, or null: the same name, a folder of the other entries with its
     * name (they are "name/..."), or an entry with the name of one of its folders. A file and a folder cannot have
     * the same name on disk.
     *
     * @param array<string, true> $names   the other entries, by name
     * @param array<string, true> $folders their folders, by name ("a" and "a/b" for "a/b/c.xhtml"; foldersOf())
     */
    public static function clash(string $name, array $names, array $folders): ?string
    {
        if (isset($names[$name]) || isset($folders[$name])) {
            return $name;
        }
        foreach (self::foldersOf($name) as $folder) {
            if (isset($names[$folder])) {
                return $folder;
            }
        }

        return null;
    }

    /**
     * The folders of an entry name, nearest first ("a/b" then "a" for "a/b/c.xhtml").
     *
     * @return list<string>
     */
    public static function foldersOf(string $name): array
    {
        $folders = [];
        while (($position = strrpos($name, '/')) !== false) {
            $name = substr($name, 0, $position);
            $folders[] = $name;
        }

        return $folders;
    }

    private function getBookDir(int $bookId): string
    {
        return rtrim($this->rootDir, '/') . '/' . $bookId;
    }

    /**
     * @return list<array{name: string, sha1: string, size: int}>
     */
    private function extractEntries(\ZipArchive $zip, string $target): array
    {
        if ($zip->numFiles > $this->maxEntries) {
            throw new EditorException(sprintf('The EPUB has %d entries, at most %d can be edited.', $zip->numFiles, $this->maxEntries));
        }

        $entries = [];
        $names = [];
        $folders = [];
        $total = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index, \ZipArchive::FL_UNCHANGED);
            if ($stat === false) {
                throw new EpubReadException(sprintf('Entry %d of the zip cannot be read.', $index));
            }
            $name = self::checkEntryName($stat['name']);
            if ($name === null) {
                continue;
            }
            if (($stat['encryption_method'] ?? 0) !== \ZipArchive::EM_NONE) {
                throw new EditorException(sprintf('The entry "%s" is encrypted in the zip.', $name));
            }
            if (isset($names[$name])) {
                throw new EditorException(sprintf('The EPUB has the entry "%s" twice.', $name));
            }
            // A file and a folder with the same name cannot both exist on disk
            $clash = self::clash($name, $names, $folders);
            if ($clash !== null) {
                throw new EditorException(sprintf('The EPUB has "%s" both as a file and as a folder.', $clash));
            }
            foreach (self::foldersOf($name) as $folder) {
                $folders[$folder] = true;
            }
            $names[$name] = true;

            $declared = (int) $stat['size'];
            $total += $declared;
            if ($total > $this->maxTotalBytes) {
                throw new EditorException(sprintf('The EPUB is larger than %s MB once extracted.', round($this->maxTotalBytes / 1024 / 1024, 1)));
            }

            [$sha1, $size] = $this->extractEntry($zip, $index, $name, $declared, $target);
            $entries[] = ['name' => $name, 'sha1' => $sha1, 'size' => $size];
        }

        return $entries;
    }

    /**
     * Writes one entry, never more bytes than its header declares.
     *
     * @return array{string, int} sha1 and size of the written file
     */
    private function extractEntry(\ZipArchive $zip, int $index, string $name, int $declared, string $target): array
    {
        $path = $target . '/' . $name;
        $folder = dirname($path);
        if (!is_dir($folder)) {
            $this->filesystem->mkdir($folder, 0775);
        }
        $input = $zip->getStreamIndex($index);
        if ($input === false) {
            throw new EpubReadException(sprintf('The entry "%s" cannot be read.', $name));
        }
        $output = fopen($path, 'xb');
        if ($output === false) {
            fclose($input);
            throw new \RuntimeException(sprintf('The entry "%s" cannot be written in the working copy.', $name));
        }
        $hash = hash_init('sha1');
        $size = 0;
        try {
            while (!feof($input)) {
                $chunk = fread($input, 65536);
                if ($chunk === false) {
                    throw new EpubReadException(sprintf('The entry "%s" cannot be read.', $name));
                }
                $size += strlen($chunk);
                if ($size > $declared) {
                    throw new EditorException(sprintf('The entry "%s" is larger than its zip header says.', $name));
                }
                hash_update($hash, $chunk);
                if (fwrite($output, $chunk) !== strlen($chunk)) {
                    throw new \RuntimeException(sprintf('The entry "%s" cannot be written in the working copy (disk full?).', $name));
                }
            }
        } finally {
            fclose($input);
            fclose($output);
        }
        if ($size !== $declared) {
            throw new EpubReadException(sprintf('The entry "%s" is damaged in the zip.', $name));
        }

        return [hash_final($hash), $size];
    }
}
