<?php

namespace App\BooksBundle\Service\Editor;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Model\Epub\EpubArchive;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Repository\BookEditSessionRepository;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\Epub\EpubPackageReader;

/**
 * The .bak of a book open in the editor (README §6.17): "<name>.epub.bak" next to the book, the book as it was
 * before the first Save of the editor session that wrote it (EpubPacker::replace(), README §6.3). It is the editor's
 * one checkpoint: there are no others, and none is made by hand (the production disk is a Raspberry Pi's).
 *
 * - compare(): the files of the .bak against the working copy as it is now: changed, only in the .bak, only in the
 *   working copy, and how many are identical;
 * - readFile(): one file of the .bak, for the diff of the editor page;
 * - restore(): files of the .bak written into the working copy, or the whole book, through BookEditor::change(). It
 *   changes the working copy only: Save writes it into the .epub, Discard undoes it.
 *
 * The .bak is a zip from anywhere (made by hand, copied over Samba): it is read with EpubArchive (read-only, every
 * read capped at the size its header declares), and its entries are checked as the extraction checks a book's
 * (EpubWorkspace::extract(): safe names, no name twice, no file and folder with one name, no zip-encrypted entry,
 * at most 10,000 entries and 1 GB) before anything of it is compared, served or written. Every path asked from
 * outside is looked up in that list of names, never given to the zip.
 *
 * "mimetype" is left out on both sides: a Save always writes its own (README §6.3), whatever the copy holds.
 */
class BookBackup
{
    /** What EpubPacker::replace() adds to the book's file name for its copy */
    public const string SUFFIX = '.bak';

    public const string STATUS_CHANGED = 'changed';
    public const string STATUS_ONLY_BACKUP = 'only_backup';
    public const string STATUS_ONLY_COPY = 'only_copy';

    private const string MIMETYPE = 'mimetype';

    public function __construct(
        private readonly BookEditor                $editor,
        private readonly BookFileLocator           $locator,
        private readonly EpubWorkspace             $workspace,
        private readonly EpubPackageReader         $packageReader,
        private readonly BookEditSessionRepository $sessions,
    ) {
    }

    /**
     * The .bak of the book against its working copy as it is now. Each file of either side is paired with the file
     * of the other side that has its name by the working copy's lookup (exact, then NFC, then another letter case;
     * README §6.2), one to one, exact names first. A pair is identical when both have the same size and the same
     * CRC-32 (the .bak's as its zip records it, so that nothing of the .bak is inflated to compare).
     *
     * @return array{
     *     exists: bool, name: string, size: ?int, modified: ?string,
     *     files: list<array{path: string, backup_path: ?string, status: string, size: ?int, backup_size: ?int, text: bool}>,
     *     identical: int
     * } files: the pairs that differ (path is the name in the working copy, else in the .bak; backup_path the name
     *   in the .bak), in the .bak's zip order, then the files only in the working copy in its order
     *
     * @throws EditorNotFoundException when the book is not open in the editor
     * @throws EditorException|EpubReadException when the .bak is not a zip the editor can read safely
     */
    public function compare(Book $book): array
    {
        return $this->editor->inspect($book, function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($book): array {
            $path = $this->backupPath($book);
            $answer = ['exists' => $path !== null, 'name' => basename($this->locator->locateBook($book)) . self::SUFFIX, 'size' => null, 'modified' => null, 'files' => [], 'identical' => 0];
            if ($path === null) {
                return $answer;
            }
            $answer['size'] = (int) filesize($path);
            // When it was written: copy() gives the .bak the time of the copy, not the book's
            $answer['modified'] = (new \DateTimeImmutable('@' . filemtime($path)))->format(\DATE_ATOM);

            $archive = EpubArchive::open($path);
            try {
                [$pairs, $copyOnly] = self::pair($this->filesOf($archive), $copy);
            } finally {
                $archive->close();
            }
            foreach ($pairs as ['file' => $file, 'copy' => $copyName]) {
                if ($copyName === null) {
                    $answer['files'][] = ['path' => $file['name'], 'backup_path' => $file['name'], 'status' => self::STATUS_ONLY_BACKUP, 'size' => null, 'backup_size' => $file['size'], 'text' => EpubTreeBuilder::isTextEntry($file['name'], $package)];
                } elseif (self::isIdentical($copy, $copyName, $file)) {
                    ++$answer['identical'];
                } else {
                    $answer['files'][] = ['path' => $copyName, 'backup_path' => $file['name'], 'status' => self::STATUS_CHANGED, 'size' => self::sizeOf($copy, $copyName), 'backup_size' => $file['size'], 'text' => EpubTreeBuilder::isTextEntry($copyName, $package)];
                }
            }
            foreach ($copyOnly as $copyName) {
                $answer['files'][] = ['path' => $copyName, 'backup_path' => null, 'status' => self::STATUS_ONLY_COPY, 'size' => self::sizeOf($copy, $copyName), 'backup_size' => null, 'text' => EpubTreeBuilder::isTextEntry($copyName, $package)];
            }

            return $answer;
        });
    }

    /**
     * One file of the .bak as it is, for the diff of the editor page: its name in the .bak, content, media type (from
     * the .bak's own package document, else from its extension) and ETag (the sha1 of the content).
     *
     * @return array{path: string, content: string, media_type: string, etag: string}
     *
     * @throws EditorNotFoundException when the book is not open in the editor, has no .bak, or the .bak no such file
     * @throws EditorException|EpubReadException when the .bak cannot be read safely, or the file is too large
     */
    public function readFile(Book $book, string $path): array
    {
        return $this->editor->inspect($book, function () use ($book, $path): array {
            $backupPath = $this->backupPath($book) ?? throw new EditorNotFoundException('The book has no .bak.');
            $archive = EpubArchive::open($backupPath);
            try {
                $file = self::find($this->filesOf($archive), $path);
                $content = self::readEntry($archive, $file);
                try {
                    $package = $this->packageReader->read($archive);
                } catch (EpubReadException) {
                    $package = null;
                }
            } finally {
                $archive->close();
            }

            return [
                'path' => $file['name'],
                'content' => $content,
                'media_type' => EpubTreeBuilder::mediaTypeOf($file['name'], $package),
                'etag' => sha1($content),
            ];
        });
    }

    /**
     * Restores files of the .bak into the working copy, under the book's lock (BookEditor::change()):
     * - a file in both (paired as compare() pairs them) is written with the .bak's bytes, under its name in the
     *   working copy, unless it already has them. Written back to the bytes it had at the last save, it is no change
     *   any more (its baseline, README §6.1);
     * - a file in both that the session renamed (it has an original name) is deleted and added back under its name in
     *   the .bak, as below: written in place, it would keep its original name, and a Save would take it for a rename
     *   and move the readers' anchors with it;
     * - a file only in the .bak is added back under its name in the .bak. When that name is one the last save had
     *   and the session deleted since (a removed name), and the .epub is still the one of the last save, the file
     *   takes back its baseline from it (EpubWorkingCopy::reclaimRemovedName()): put back as it was, it is no
     *   change either;
     * - with $all, the whole .bak: every file that differs, every file only in the .bak, and the files only in the
     *   working copy are deleted, so that the working copy holds the .bak's files with the .bak's bytes, under the
     *   .bak's names: a pair matched by NFC or letter case only is deleted and added back too (the files added back
     *   go at the end of the zip order).
     *
     * Nothing touches the package document: a file restored alone that the manifest no longer lists (it was deleted
     * with its item) comes back outside the manifest, and the Book Browser flags it; restoring the package document
     * too, or the whole book, brings the item back.
     *
     * Everything is checked before anything is changed: the paths (each a file of the .bak), the size of each file
     * (64 MB at most, what the editor serves whole), the names added (the extraction's rules against the files that
     * stay, and nothing on disk at their place but a folder of files deleted first), the limits of a working copy
     * (10,000 files, 1 GB), and the bytes of every file to write: each is read once and checked against the size and
     * CRC the zip records, so that a damaged entry changes nothing. Only a disk error while writing stops a restore
     * halfway, as any change of the editor: the files restored before it stay, and the next state tells.
     *
     * @param list<string> $paths files of the .bak (the lookup's rules); ignored with $all
     *
     * @return array{result: array{restored: list<string>, added: list<string>, deleted: list<string>}, changed: list<array{path: string, etag: string}>, added: list<string>, renamed: list<array{from: string, to: string}>, deleted: list<string>, state: array}
     *
     * @throws EditorNotFoundException when the book is not open in the editor, or the .bak has no such file
     * @throws EditorException|EpubReadException when the book has no .bak, the .bak cannot be read safely, or a file
     *                                           cannot be restored
     */
    public function restore(Book $book, array $paths, bool $all): array
    {
        return $this->editor->change($book, 'restore', function (EpubWorkingCopy $copy) use ($book, $paths, $all): array {
            $backupPath = $this->backupPath($book) ?? throw new EditorException('The book has no .bak to restore from.');
            $archive = EpubArchive::open($backupPath);
            try {
                return $this->restoreFrom($book, $archive, $copy, $paths, $all);
            } finally {
                $archive->close();
            }
        });
    }

    /**
     * @param list<string> $paths
     *
     * @return array{restored: list<string>, added: list<string>, deleted: list<string>}
     */
    private function restoreFrom(Book $book, EpubArchive $archive, EpubWorkingCopy $copy, array $paths, bool $all): array
    {
        $files = $this->filesOf($archive);
        [$pairs, $copyOnly] = self::pair($files, $copy);

        // The plan: the pairs to write, the files of the .bak to add, the entries of the working copy to delete
        $chosen = $pairs;
        $delete = $all ? $copyOnly : [];
        if (!$all) {
            if ($paths === []) {
                throw new EditorException('No file to restore.');
            }
            $byName = [];
            foreach ($pairs as $pair) {
                $byName[$pair['file']['name']] = $pair;
            }
            $chosen = [];
            foreach ($paths as $path) {
                $name = self::find($files, $path)['name'];
                $chosen[$name] = $byName[$name];
            }
        }
        $write = [];
        $add = [];
        foreach ($chosen as $pair) {
            if ($pair['copy'] === null) {
                $add[] = $pair['file'];
            } elseif ($copy->getOriginalName($pair['copy']) !== null || ($all && $pair['copy'] !== $pair['file']['name'])) {
                // A file renamed since the last save, or (whole book) paired by NFC or letter case only, comes back as
                // the .bak's file under the .bak's name: deleted, then added again. Written in place, it would keep
                // its original name, and a Save would take it for a rename (and move the readers' anchors with it)
                $delete[] = $pair['copy'];
                $add[] = $pair['file'];
            } elseif (!self::isIdentical($copy, $pair['copy'], $pair['file'])) {
                $write[] = $pair;
            }
        }

        // Checked before anything is changed
        foreach ([...array_column($write, 'file'), ...$add] as $file) {
            if ($file['size'] > BookEditor::MAX_SERVED_BYTES) {
                throw new EditorException(sprintf('"%s" of the .bak is too large to be restored here (%d MB at most).', $file['name'], BookEditor::MAX_SERVED_BYTES / 1024 / 1024));
            }
        }
        $this->checkLimits($copy, $write, $add, $delete);
        self::checkNames($copy, $add, $delete);
        // Every file to write is read once first, one at a time: a damaged entry (its size or CRC) stops the restore
        // before anything is changed, not halfway
        foreach ([...array_column($write, 'file'), ...$add] as $file) {
            self::readEntry($archive, $file);
        }

        // Then the changes: the deletes first, so that their names and folders are free
        foreach ($delete as $name) {
            $copy->remove($name);
        }
        $restored = [];
        foreach ($write as ['file' => $file, 'copy' => $copyName]) {
            $content = self::readEntry($archive, $file);
            // The same bytes, whatever the CRC said: nothing to write, the session stays as it is
            if (sha1($content) !== $copy->currentSha1($copyName)) {
                $copy->write($copyName, $content);
                $restored[] = $copyName;
            }
        }
        $added = [];
        foreach ($add as $file) {
            $copy->add($file['name'], self::readEntry($archive, $file));
            $added[] = $file['name'];
        }
        $this->reclaimRemovedNames($book, $copy, [...$restored, ...$added]);

        return ['restored' => $restored, 'added' => $added, 'deleted' => $delete];
    }

    /**
     * The path of the .bak of the book, or null when it has none. A link must lead to a file of the library, as for
     * the book itself (BookFileLocator).
     *
     * @throws InvalidBookPathException|BookFileNotFoundException when the file of the book cannot be found
     */
    private function backupPath(Book $book): ?string
    {
        $path = $this->locator->locateBook($book) . self::SUFFIX;
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return null;
        }
        $real = realpath($path);
        $baseDir = realpath((string) $book->getLibrary()?->getBasePath());
        if ($real === false || $baseDir === false || !str_starts_with($real, $baseDir . DIRECTORY_SEPARATOR)) {
            throw new InvalidBookPathException('Access denied: the .bak points outside the library.');
        }

        return $real;
    }

    /**
     * The files of the .bak in zip order, checked as the extraction checks a book (EpubWorkspace::extract()):
     * folder entries left out, and "mimetype".
     *
     * @return list<array{name: string, size: int, crc: int}>
     *
     * @throws EditorException|EpubReadException when the .bak could not be extracted safely
     */
    private function filesOf(EpubArchive $archive): array
    {
        if ($archive->countEntries() > $this->workspace->getMaxEntries()) {
            throw new EditorException(sprintf('The .bak has %d entries, at most %d can be read.', $archive->countEntries(), $this->workspace->getMaxEntries()));
        }
        $files = [];
        $names = [];
        $folders = [];
        $total = 0;
        foreach ($archive->getEntries() as $entry) {
            try {
                $name = EpubWorkspace::checkEntryName($entry['name']);
            } catch (EditorException $e) {
                throw new EditorException('The .bak cannot be read safely. ' . $e->getMessage(), 0, $e);
            }
            if ($name === null) {
                continue;
            }
            if ($entry['encryption_method'] !== \ZipArchive::EM_NONE) {
                throw new EditorException(sprintf('The entry "%s" of the .bak is encrypted in the zip.', $name));
            }
            if (isset($names[$name])) {
                throw new EditorException(sprintf('The .bak has the entry "%s" twice.', $name));
            }
            $clash = EpubWorkspace::clash($name, $names, $folders);
            if ($clash !== null) {
                throw new EditorException(sprintf('The .bak has "%s" both as a file and as a folder.', $clash));
            }
            foreach (EpubWorkspace::foldersOf($name) as $folder) {
                $folders[$folder] = true;
            }
            $names[$name] = true;
            $total += $entry['size'];
            if ($total > $this->workspace->getMaxTotalBytes()) {
                throw new EditorException(sprintf('The .bak is larger than %s MB once extracted.', round($this->workspace->getMaxTotalBytes() / 1024 / 1024, 1)));
            }
            if ($name !== self::MIMETYPE) {
                $files[] = ['name' => $name, 'size' => $entry['size'], 'crc' => $entry['crc']];
            }
        }

        return $files;
    }

    /**
     * The file of the .bak that a path asked from outside designates, with the working copy's lookup
     * (EpubWorkingCopy::resolve(), README §6.2): the same name, else the same name in Unicode NFC, else the only file
     * with the same name in another letter case.
     *
     * @param list<array{name: string, size: int, crc: int}> $files
     *
     * @return array{name: string, size: int, crc: int}
     *
     * @throws EditorNotFoundException when the .bak has no such file
     */
    private static function find(array $files, string $path): array
    {
        $normalized = self::nfc($path);
        $nfcMatch = null;
        $caseMatches = [];
        foreach ($files as $file) {
            if ($file['name'] === $path) {
                return $file;
            }
            $candidate = self::nfc($file['name']);
            if ($candidate === $normalized) {
                $nfcMatch ??= $file;
            } elseif (mb_strtolower($candidate) === mb_strtolower($normalized)) {
                $caseMatches[] = $file;
            }
        }
        if ($nfcMatch !== null) {
            return $nfcMatch;
        }
        if (count($caseMatches) === 1) {
            return $caseMatches[0];
        }

        throw new EditorNotFoundException(sprintf('The .bak has no file "%s".', $path));
    }

    /**
     * Pairs the files of the .bak with the entries of the working copy, one to one: the same names first, then the
     * working copy's lookup (NFC, another letter case) among the entries not paired yet. So a .bak with "a.css" and
     * "A.css" never pairs both with one entry.
     *
     * @param list<array{name: string, size: int, crc: int}> $files
     *
     * @return array{0: list<array{file: array{name: string, size: int, crc: int}, copy: ?string}>, 1: list<string>}
     *               the pairs in the .bak's order (copy null: only in the .bak), and the entries only in the working
     *               copy, in its order
     */
    private static function pair(array $files, EpubWorkingCopy $copy): array
    {
        $entries = [];
        foreach ($copy->getEntries() as $entry) {
            if ($entry['name'] !== self::MIMETYPE) {
                $entries[$entry['name']] = true;
            }
        }
        $paired = [];
        $taken = [];
        foreach ($files as $index => $file) {
            if (isset($entries[$file['name']])) {
                $paired[$index] = $file['name'];
                $taken[$file['name']] = true;
            }
        }
        foreach ($files as $index => $file) {
            if (isset($paired[$index])) {
                continue;
            }
            $name = $copy->resolve($file['name']);
            if ($name !== null && isset($entries[$name]) && !isset($taken[$name])) {
                $paired[$index] = $name;
                $taken[$name] = true;
            }
        }

        $pairs = [];
        foreach ($files as $index => $file) {
            $pairs[] = ['file' => $file, 'copy' => isset($paired[$index]) ? (string) $paired[$index] : null];
        }
        $copyOnly = [];
        foreach ($copy->getEntries() as $entry) {
            if ($entry['name'] !== self::MIMETYPE && !isset($taken[$entry['name']])) {
                $copyOnly[] = $entry['name'];
            }
        }

        return [$pairs, $copyOnly];
    }

    /**
     * Whether a file of the working copy has the size and the CRC-32 the .bak records for its pair.
     *
     * @param array{name: string, size: int, crc: int} $file
     */
    private static function isIdentical(EpubWorkingCopy $copy, string $copyName, array $file): bool
    {
        if (self::sizeOf($copy, $copyName) !== $file['size']) {
            return false;
        }
        $crc = hash_file('crc32b', $copy->pathOf($copyName));

        return $crc !== false && hexdec($crc) === $file['crc'];
    }

    private static function sizeOf(EpubWorkingCopy $copy, string $copyName): ?int
    {
        $path = $copy->pathOf($copyName);
        clearstatcache(true, $path);
        $size = is_file($path) ? filesize($path) : false;

        return $size === false ? null : $size;
    }

    /**
     * A file of the .bak, read whole by its exact name (never more than its header declares), with the size and the
     * CRC-32 the zip records. libzip checks the CRC too, with a PHP warning when it fails: silenced here, since the
     * damaged entry is an EpubReadException with its name (a warning would be an error page in development).
     *
     * @param array{name: string, size: int, crc: int} $file
     *
     * @throws EditorException|EpubReadException when it is too large, or damaged
     */
    private static function readEntry(EpubArchive $archive, array $file): string
    {
        if ($file['size'] > BookEditor::MAX_SERVED_BYTES) {
            throw new EditorException(sprintf('"%s" of the .bak is too large to be read here (%d MB at most).', $file['name'], BookEditor::MAX_SERVED_BYTES / 1024 / 1024));
        }
        $content = @$archive->read($file['name'], BookEditor::MAX_SERVED_BYTES);
        if ($content === null || strlen($content) !== $file['size'] || hexdec(hash('crc32b', $content)) !== $file['crc']) {
            throw new EpubReadException(sprintf('The entry "%s" of the .bak is damaged.', $file['name']));
        }

        return $content;
    }

    /**
     * A working copy holds at most 10,000 files and 1 GB (EpubWorkspace), as an extraction: what it would hold once
     * the files are written, added and deleted.
     *
     * @param list<array{file: array{name: string, size: int, crc: int}, copy: string}> $write
     * @param list<array{name: string, size: int, crc: int}>                             $add
     * @param list<string>                                                                $delete
     */
    private function checkLimits(EpubWorkingCopy $copy, array $write, array $add, array $delete): void
    {
        if (count($copy->getEntries()) - count($delete) + count($add) > $this->workspace->getMaxEntries()) {
            throw new EditorException(sprintf('A book in the editor has at most %d files.', $this->workspace->getMaxEntries()));
        }
        $sizes = [];
        foreach ($copy->getEntries() as $entry) {
            $sizes[$entry['name']] = self::sizeOf($copy, $entry['name']) ?? 0;
        }
        foreach ($delete as $name) {
            unset($sizes[$name]);
        }
        foreach ($write as ['file' => $file, 'copy' => $copyName]) {
            $sizes[$copyName] = $file['size'];
        }
        $total = array_sum($sizes) + array_sum(array_column($add, 'size'));
        if ($total > $this->workspace->getMaxTotalBytes()) {
            throw new EditorException(sprintf('The book would be larger than %d MB once extracted.', $this->workspace->getMaxTotalBytes() / 1024 / 1024));
        }
    }

    /**
     * The names added back come from the .bak, whose names passed the extraction's checks: they are checked against
     * the entries that stay with the same rules (no name twice, no file and folder with one name), then on disk, as a
     * rename is (EpubWorkingCopy::checkRenameOnDisk()), so that no add fails halfway. Not checkNewName(): it refuses
     * what a book may have and the user may not add (META-INF/encryption.xml, a ":" in a name).
     *
     * @param list<array{name: string, size: int, crc: int}> $add
     * @param list<string>                                    $delete
     */
    private static function checkNames(EpubWorkingCopy $copy, array $add, array $delete): void
    {
        $deleted = array_fill_keys($delete, true);
        $names = [];
        $folders = [];
        foreach ($copy->getEntries() as $entry) {
            if (!isset($deleted[$entry['name']])) {
                $names[$entry['name']] = true;
                foreach (EpubWorkspace::foldersOf($entry['name']) as $folder) {
                    $folders[$folder] = true;
                }
            }
        }
        foreach ($add as $file) {
            $clash = EpubWorkspace::clash($file['name'], $names, $folders);
            if ($clash !== null) {
                throw new EditorException(sprintf('"%s" cannot be restored: the working copy has "%s" as a file or a folder.', $file['name'], $clash));
            }
            $names[$file['name']] = true;
            foreach (EpubWorkspace::foldersOf($file['name']) as $folder) {
                $folders[$folder] = true;
            }
        }

        // On disk: nothing left at the place of a file added (but a file deleted first), no file where a folder goes
        $dir = $copy->getDir();
        clearstatcache();
        foreach ($add as $file) {
            $path = $dir . '/' . $file['name'];
            // A folder that only holds files deleted first goes with them
            if (!isset($deleted[$file['name']]) && file_exists($path) && !(is_dir($path) && self::holdsOnly($path, $file['name'], $deleted))) {
                throw new EditorException(sprintf('"%s" is already in the folder of the working copy.', $file['name']));
            }
            foreach (EpubWorkspace::foldersOf($file['name']) as $folder) {
                if (!isset($deleted[$folder]) && file_exists($dir . '/' . $folder) && !is_dir($dir . '/' . $folder)) {
                    throw new EditorException(sprintf('The folder of "%s" cannot be created in the working copy: "%s" is a file.', $file['name'], $folder));
                }
            }
        }
    }

    /**
     * Whether a folder of the working copy holds nothing on disk but files of $names (its folders aside), so that it
     * is gone once they are deleted (EpubWorkingCopy::remove() removes the folders it leaves empty).
     *
     * @param array<string, true> $names entry names
     */
    private static function holdsOnly(string $path, string $name, array $names): bool
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file->isFile() || !isset($names[$name . '/' . substr($file->getPathname(), strlen($path) + 1)])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The entries just restored that were added since the last save under a removed name (a file of the last save
     * deleted since, then added back) take back their baseline, read from the .epub, which is the last save as long
     * as it has the session's fingerprint (size, mtime, sha1: what Save compares). Otherwise, or when anything here
     * fails, they stay added files and their names stay removed: a Save writes them all the same.
     *
     * @param list<string> $names
     */
    private function reclaimRemovedNames(Book $book, EpubWorkingCopy $copy, array $names): void
    {
        $removed = array_fill_keys($copy->getRemovedNames(), true);
        $names = array_values(array_filter($names, static fn (string $name): bool => isset($removed[$name]) && $copy->isAdded($name)));
        if ($names === []) {
            return;
        }
        try {
            $epubPath = $this->locator->locateBook($book);
            if (EpubWorkspace::fingerprint($epubPath) !== $this->sessions->findForBook($book)?->getSourceFingerprint()) {
                return;
            }
            $epub = EpubArchive::open($epubPath);
        } catch (\Throwable) {
            return;
        }
        try {
            foreach ($names as $name) {
                try {
                    // Its exact name: the removed names are the names of the last save
                    if ($epub->getRealName($name) !== $name) {
                        continue;
                    }
                    $content = $epub->read($name, BookEditor::MAX_SERVED_BYTES);
                } catch (EpubReadException) {
                    continue;
                }
                if ($content !== null) {
                    $copy->reclaimRemovedName($name, sha1($content), strlen($content));
                }
            }
        } finally {
            $epub->close();
        }
    }

    private static function nfc(string $name): string
    {
        $normalized = \Normalizer::normalize($name, \Normalizer::FORM_C);

        return $normalized === false ? $name : $normalized;
    }
}
