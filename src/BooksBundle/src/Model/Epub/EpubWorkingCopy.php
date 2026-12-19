<?php

namespace App\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Service\Editor\EpubWorkspace;

/**
 * The working copy of an EPUB in the editor: the folder where its entries were extracted (EpubWorkspace), and the
 * list of its entries as they are now, in their zip order (README §6.1):
 * - each entry has the sha1 and size of its content at the last save (or extraction): its "baseline";
 * - an entry renamed (or moved) since then has its name at the last save in "original";
 * - an entry added since then has no baseline (ADDED_SHA1, ADDED_SIZE): it is always "modified";
 * - the names of the last save whose file was deleted (not renamed) are the "removed" ones, even when another file
 *   took the name since: the .epub still has the deleted one until a Save.
 *
 * Every name asked from outside is looked up in that list (resolve()): a path is never built from what the browser
 * sent, so nothing outside the folder, nor a file the EPUB does not have, can be read or written. The new names
 * (add(), rename()) are checked first (checkNewName()), with the rules of the extraction.
 *
 * The list changes only under the book's lock (BookEditor::change()), which stores it back into the session.
 */
final class EpubWorkingCopy implements EpubEntryReader
{
    /** The baseline of an entry added in the editor: no content was saved under its name */
    public const string ADDED_SHA1 = '';
    public const int ADDED_SIZE = -1;

    /** Characters the OCF specification forbids in file names (besides the control characters) */
    private const string FORBIDDEN_CHARACTERS = '"*:<>?\\|';

    /** @var list<array{name: string, sha1: string, size: int, original?: string}> */
    private array $entries;

    /** @var array<string, int> position of each entry in $entries, by exact name */
    private array $byName;

    /** @var list<string> */
    private array $removed;

    /** The list and the removed names as given: what tells whether they changed (isListChanged()) */
    private readonly string $loaded;

    /** @var array<string, true> entries written through this object (write()), by exact name */
    private array $written = [];

    /** @var array<string, string> what this object renamed: name now => name when it was loaded */
    private array $renamedHere = [];

    /** @var array<string, true> entries this object added, by name now */
    private array $addedHere = [];

    /** @var list<string> entries this object deleted, by their name when it was loaded */
    private array $deletedHere = [];

    /**
     * @param list<array{name: string, sha1: string, size: int, original?: string}> $entries
     * @param list<string>                                                       $removed
     */
    public function __construct(private readonly string $dir, array $entries, array $removed = [])
    {
        $this->entries = array_values($entries);
        $this->removed = array_values($removed);
        $this->index();
        $this->loaded = serialize([$this->entries, $this->removed]);
    }

    /**
     * The folder of the entries, without a trailing slash.
     */
    public function getDir(): string
    {
        return $this->dir;
    }

    /**
     * The entries as they are now, in zip order, with their baseline (and their original name when renamed).
     *
     * @return list<array{name: string, sha1: string, size: int, original?: string}>
     */
    public function getEntries(): array
    {
        return $this->entries;
    }

    /**
     * The names of the last save whose file was deleted (not renamed), whether or not another file has the name now.
     *
     * @return list<string>
     */
    public function getRemovedNames(): array
    {
        return $this->removed;
    }

    /**
     * The entries renamed since the last save: name at the last save => name now.
     *
     * @return array<string, string>
     */
    public function getRenames(): array
    {
        $renames = [];
        foreach ($this->entries as $entry) {
            if (isset($entry['original'])) {
                $renames[$entry['original']] = $entry['name'];
            }
        }

        return $renames;
    }

    /**
     * Whether the entry was added since the last save.
     */
    public function isAdded(string $entryName): bool
    {
        $entry = $this->entry($entryName);

        return $entry !== null && $entry['size'] === self::ADDED_SIZE;
    }

    /**
     * The name the entry had at the last save, when it was renamed since; null otherwise.
     */
    public function getOriginalName(string $entryName): ?string
    {
        return $this->entry($entryName)['original'] ?? null;
    }

    /**
     * Whether the list of entries or the removed names changed since this object was made: what the session must
     * store again.
     */
    public function isListChanged(): bool
    {
        return serialize([$this->entries, $this->removed]) !== $this->loaded;
    }

    /**
     * The entry name that a name asked from outside designates, or null when the EPUB has none:
     * - the same name;
     * - else the same name once both are in Unicode NFC (an href written on another system than the zip names);
     * - else the only entry with the same name in another letter case (hrefs of some EPUBs do not match the case
     *   of their files, and the readers forgive it).
     */
    public function resolve(string $name): ?string
    {
        if (isset($this->byName[$name])) {
            return $name;
        }
        $normalized = self::nfc($name);
        $caseMatches = [];
        foreach ($this->entries as $entry) {
            $candidate = self::nfc($entry['name']);
            if ($candidate === $normalized) {
                return $entry['name'];
            }
            if (mb_strtolower($candidate) === mb_strtolower($normalized)) {
                $caseMatches[] = $entry['name'];
            }
        }

        return count($caseMatches) === 1 ? $caseMatches[0] : null;
    }

    /**
     * Absolute path of an entry of the list.
     *
     * @throws EditorNotFoundException when the name is not an entry of the list
     */
    public function pathOf(string $entryName): string
    {
        if (!isset($this->byName[$entryName])) {
            throw new EditorNotFoundException(sprintf('The book has no file "%s".', $entryName));
        }

        return $this->dir . '/' . $entryName;
    }

    /**
     * The sha1 the entry had at the last save (ADDED_SHA1 for an entry added since).
     */
    public function getOriginalSha1(string $entryName): ?string
    {
        return $this->entry($entryName)['sha1'] ?? null;
    }

    /**
     * The sha1 of the entry as it is now in the working copy; null when its file is missing.
     */
    public function currentSha1(string $entryName): ?string
    {
        $path = $this->pathOf($entryName);
        if (!is_file($path)) {
            return null;
        }
        $sha1 = sha1_file($path);

        return $sha1 === false ? null : $sha1;
    }

    /**
     * Entries whose content differs from the last save (or is missing), and the entries added since, in zip order.
     * A renamed entry with its content as it was is not here (getChangedNames()).
     *
     * @return list<string>
     */
    public function getModifiedNames(): array
    {
        $modified = [];
        foreach ($this->entries as $entry) {
            $path = $this->dir . '/' . $entry['name'];
            clearstatcache(true, $path);
            $size = is_file($path) ? filesize($path) : false;
            // Same size: only the content can tell. An added entry never has its baseline size (-1)
            if ($size !== $entry['size'] || sha1_file($path) !== $entry['sha1']) {
                $modified[] = $entry['name'];
            }
        }

        return $modified;
    }

    /**
     * Entries that differ from the last save in any way: their content (or added), or their name. In zip order.
     *
     * @param list<string>|null $modified getModifiedNames(), when already known
     *
     * @return list<string>
     */
    public function getChangedNames(?array $modified = null): array
    {
        $changed = array_flip($modified ?? $this->getModifiedNames());
        $names = [];
        foreach ($this->entries as $entry) {
            if (isset($changed[$entry['name']]) || isset($entry['original'])) {
                $names[] = $entry['name'];
            }
        }

        return $names;
    }

    /**
     * How many changes a Save would write: the entries changed (content, added, renamed) and the removed names.
     *
     * @param list<string>|null $modified getModifiedNames(), when already known
     */
    public function getChangeCount(?array $modified = null): int
    {
        return count($this->getChangedNames($modified)) + count($this->removed);
    }

    /**
     * Whether a Save would write anything.
     */
    public function hasChanges(): bool
    {
        if ($this->removed !== [] || $this->getRenames() !== []) {
            return true;
        }

        return $this->getModifiedNames() !== [];
    }

    /**
     * The entries as they are now on disk (same names and order, current sha1 and size, no original name): what a
     * Save writes, and the list of the session after it.
     *
     * @return list<array{name: string, sha1: string, size: int}>
     *
     * @throws EpubReadException when a file of the working copy is missing
     */
    public function snapshot(): array
    {
        $entries = [];
        foreach ($this->entries as $entry) {
            $path = $this->dir . '/' . $entry['name'];
            clearstatcache(true, $path);
            if (!is_file($path)) {
                throw new EpubReadException(sprintf('The file "%s" of the working copy is missing.', $entry['name']));
            }
            $entries[] = ['name' => $entry['name'], 'sha1' => (string) sha1_file($path), 'size' => (int) filesize($path)];
        }

        return $entries;
    }

    public function read(string $name, int $maxBytes = EpubArchive::MAX_TEXT_BYTES): ?string
    {
        $entryName = $this->resolve($name);
        if ($entryName === null) {
            return null;
        }
        $path = $this->pathOf($entryName);
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return null;
        }
        $size = filesize($path);
        if ($size > $maxBytes) {
            throw new EpubReadException(sprintf('EPUB entry "%s" is too large (%d bytes, at most %d).', $entryName, $size, $maxBytes));
        }
        $content = file_get_contents($path);
        if ($content === false) {
            throw new EpubReadException(sprintf('EPUB entry "%s" cannot be read.', $entryName));
        }

        return $content;
    }

    public function has(string $name): bool
    {
        return $this->resolve($name) !== null;
    }

    /**
     * Replaces the content of an entry: written to a temporary file of the same folder, then renamed over it, so a
     * reader never sees half a file.
     *
     * @throws EditorNotFoundException when the name is not an entry of the list
     */
    public function write(string $entryName, string $content): void
    {
        $path = $this->pathOf($entryName);
        $this->writeFile($path, $content, $entryName);
        $this->written[$entryName] = true;
    }

    /**
     * The entries written through this object (write()), in the order of their first write, by their name now: what
     * a change made on the server (BookEditor::change()) reports to the open tabs.
     *
     * @return list<string>
     */
    public function getWrittenNames(): array
    {
        return array_keys($this->written);
    }

    /**
     * What this object did to the list, for the open tabs of the editor (BookEditor::change()): the entries it
     * added (names now), renamed (from their name when it was loaded to their name now) and deleted (names when it
     * was loaded).
     *
     * @return array{added: list<string>, renamed: list<array{from: string, to: string}>, deleted: list<string>}
     */
    public function getListChangesHere(): array
    {
        $renamed = [];
        foreach ($this->renamedHere as $to => $from) {
            $renamed[] = ['from' => $from, 'to' => $to];
        }

        return ['added' => array_keys($this->addedHere), 'renamed' => $renamed, 'deleted' => $this->deletedHere];
    }

    /**
     * Checks a name given for a new entry (a file added, a rename) and gives it in Unicode NFC:
     * - the rules of the extraction (EpubWorkspace::nameProblem()), and the characters the OCF specification
     *   forbids in file names (control characters, " * : < > ? \ |, a name ending with ".");
     * - not "mimetype" nor in META-INF/ (the files of the container, at fixed places);
     * - no entry with the same name by resolve()'s rules (exact, NFC, other letter case: the hrefs of the book could
     *   designate either), and no file and folder with one name, in any letter case (one name on a case-insensitive
     *   file system). $renaming is the entry being renamed: it may take its own name in another letter case, but
     *   its name cannot become a folder of the new one, nor the new name one of its folders: it is still there
     *   when the file is moved.
     *
     * @throws EditorException with the reason, for the user
     */
    public function checkNewName(string $name, ?string $renaming = null): string
    {
        $name = self::nfc(trim($name));
        $problem = EpubWorkspace::nameProblem($name);
        if ($problem !== null) {
            throw new EditorException(match ($problem) {
                EpubWorkspace::NAME_EMPTY_OR_LONG => sprintf('"%s": a file name cannot be empty, nor longer than 255 bytes (1024 for the whole path).', $name),
                EpubWorkspace::NAME_NOT_UTF8 => 'The file name is not UTF-8.',
                default => sprintf('"%s" is not a valid path inside the book: no "/" at the start or twice in a row, no "." or ".." folder, no backslash.', $name),
            });
        }
        // The C0 and C1 control characters (U+0080 to U+009F, such as U+0085): OCF forbids both
        if (preg_match('/[\x{00}-\x{1F}\x{7F}-\x{9F}]/u', $name) || strpbrk($name, self::FORBIDDEN_CHARACTERS) !== false) {
            throw new EditorException(sprintf('"%s": file names in an EPUB cannot have control characters nor any of %s.', $name, implode(' ', str_split(self::FORBIDDEN_CHARACTERS))));
        }
        foreach (explode('/', $name) as $segment) {
            if (str_ends_with($segment, '.')) {
                throw new EditorException(sprintf('"%s": a file or folder name in an EPUB cannot end with ".".', $name));
            }
        }
        if ($name === 'mimetype' || str_starts_with(strtolower($name), 'meta-inf/') || strcasecmp($name, 'META-INF') === 0) {
            throw new EditorException(sprintf('"%s": "mimetype" and the META-INF folder are the container\'s own files.', $name));
        }

        $existing = $this->resolve($name);
        if ($existing !== null && $existing !== $renaming) {
            throw new EditorException($existing === $name
                ? sprintf('The book already has a file "%s".', $name)
                : sprintf('The book already has "%s": the links of the book could not tell the two apart.', $existing));
        }
        // Without letter case: a file "a.jpg" and a folder "A.JPG" are one name on a case-insensitive file system
        $names = [];
        $folders = [];
        foreach ($this->entries as $entry) {
            $folded = mb_strtolower(self::nfc($entry['name']));
            if ($entry['name'] !== $renaming) {
                $names[$folded] = true;
            } elseif (str_starts_with(mb_strtolower($name), $folded . '/')) {
                throw new EditorException(sprintf('"%s" would be both a file and a folder.', $entry['name']));
            }
            foreach (EpubWorkspace::foldersOf($folded) as $folder) {
                $folders[$folder] = true;
            }
        }
        if (isset($names[mb_strtolower($name)]) || isset($folders[mb_strtolower($name)])) {
            throw new EditorException(sprintf('"%s" would be both a file and a folder.', $name));
        }
        foreach (EpubWorkspace::foldersOf($name) as $folder) {
            if (isset($names[mb_strtolower($folder)])) {
                throw new EditorException(sprintf('"%s" would be both a file and a folder.', $folder));
            }
        }

        return $name;
    }

    /**
     * Checks on disk, changing nothing, that an entry can take a new name that went through checkNewName(): nothing
     * is at the new name (but the entry itself in another letter case), and no file is where one of its folders
     * must go. A second guard, for what the list does not show (a file or folder left in the working copy's folder):
     * a rename writes the references first, and must not then fail on disk.
     *
     * @throws EditorNotFoundException when the name is not an entry of the list
     * @throws EditorException         when the new name is taken on disk
     */
    public function checkRenameOnDisk(string $from, string $to): void
    {
        $this->pathOf($from);
        if ($from === $to) {
            return;
        }
        $path = $this->dir . '/' . $to;
        clearstatcache();
        // As rename(): another letter case of the same name is the same file on a case-insensitive file system
        if (file_exists($path) && strcasecmp($from, $to) !== 0) {
            throw new EditorException(sprintf('"%s" is already in the folder of the working copy.', $to));
        }
        foreach (EpubWorkspace::foldersOf($to) as $folder) {
            if (file_exists($this->dir . '/' . $folder) && !is_dir($this->dir . '/' . $folder)) {
                throw new EditorException(sprintf('The folder of "%s" cannot be created in the working copy: "%s" is a file.', $to, $folder));
            }
        }
    }

    /**
     * Adds an entry with its content, at the end of the list (after the entries the book had). Its name must have
     * gone through checkNewName(). A removed name stays removed: the new file is another one.
     *
     * @throws EditorException when something is already there on disk
     */
    public function add(string $name, string $content): void
    {
        if (isset($this->byName[$name])) {
            throw new EditorException(sprintf('The book already has a file "%s".', $name));
        }
        $path = $this->dir . '/' . $name;
        $this->makeFolders($path, $name);
        clearstatcache(true, $path);
        if (file_exists($path)) {
            throw new EditorException(sprintf('"%s" is already in the folder of the working copy.', $name));
        }
        $this->writeFile($path, $content, $name);
        $this->entries[] = ['name' => $name, 'sha1' => self::ADDED_SHA1, 'size' => self::ADDED_SIZE];
        $this->index();
        $this->addedHere[$name] = true;
    }

    /**
     * Makes an entry added since the last save under a removed name (a name of the last save whose file was deleted
     * since) that file of the last save again: the entry takes the sha1 and size the file had at the last save as
     * its baseline, and the name leaves the removed names. A file deleted, then put back as it was, is then no
     * change; put back with other content, it is one changed file instead of a deleted one and an added one (a
     * restore from the .bak, README §6.17). Its place in the list stays the one add() gave it.
     *
     * @throws EditorException when the entry was not added since the last save, or its name is not a removed one
     */
    public function reclaimRemovedName(string $entryName, string $sha1, int $size): void
    {
        $entry = $this->entry($entryName);
        if ($entry === null || $entry['size'] !== self::ADDED_SIZE || !in_array($entryName, $this->removed, true)) {
            throw new EditorException(sprintf('"%s" is not a file of the last save added again.', $entryName));
        }
        $this->entries[$this->byName[$entryName]] = ['name' => $entryName, 'sha1' => $sha1, 'size' => $size];
        $this->removed = array_values(array_filter($this->removed, static fn (string $name): bool => $name !== $entryName));
    }

    /**
     * Removes an entry: its file, and its folders left empty. A name of the last save goes into the removed names
     * (its original one for an entry renamed since); an entry added since leaves nothing behind.
     *
     * @throws EditorNotFoundException when the name is not an entry of the list
     */
    public function remove(string $entryName): void
    {
        $path = $this->pathOf($entryName);
        $entry = $this->entries[$this->byName[$entryName]];
        if (is_file($path) && !unlink($path)) {
            throw new \RuntimeException(sprintf('The file "%s" of the working copy cannot be removed.', $entryName));
        }
        $this->removeEmptyFolders($entryName);

        unset($this->entries[$this->byName[$entryName]], $this->written[$entryName]);
        $this->entries = array_values($this->entries);
        if ($entry['size'] !== self::ADDED_SIZE && !in_array($entry['original'] ?? $entryName, $this->removed, true)) {
            $this->removed[] = $entry['original'] ?? $entryName;
        }
        $this->index();

        if (isset($this->addedHere[$entryName])) {
            unset($this->addedHere[$entryName]);
        } else {
            $this->deletedHere[] = $this->renamedHere[$entryName] ?? $entryName;
            unset($this->renamedHere[$entryName]);
        }
    }

    /**
     * Renames (or moves) an entry, keeping its place in the list. The new name must have gone through
     * checkNewName(). The entry keeps its first original name; renamed back to it, it has none any more.
     *
     * @throws EditorNotFoundException when the name is not an entry of the list
     * @throws EditorException         when something is already there on disk
     */
    public function rename(string $from, string $to): void
    {
        $fromPath = $this->pathOf($from);
        if ($from === $to) {
            return;
        }
        $toPath = $this->dir . '/' . $to;
        $this->makeFolders($toPath, $to);
        clearstatcache(true, $toPath);
        // Another letter case of the same name is the same file on a case-insensitive file system
        if (file_exists($toPath) && strcasecmp($from, $to) !== 0) {
            throw new EditorException(sprintf('"%s" is already in the folder of the working copy.', $to));
        }
        if (!rename($fromPath, $toPath)) {
            throw new \RuntimeException(sprintf('The file "%s" of the working copy cannot be renamed.', $from));
        }
        clearstatcache();
        $this->removeEmptyFolders($from);

        $position = $this->byName[$from];
        $entry = $this->entries[$position];
        if ($entry['size'] !== self::ADDED_SIZE) {
            $entry['original'] ??= $from;
            if ($entry['original'] === $to) {
                unset($entry['original']);
            }
        }
        $entry['name'] = $to;
        $this->entries[$position] = $entry;
        $this->index();

        // The written names follow, in their order
        if (isset($this->written[$from])) {
            $written = [];
            foreach ($this->written as $name => $true) {
                $written[$name === $from ? $to : $name] = $true;
            }
            $this->written = $written;
        }
        if (isset($this->addedHere[$from])) {
            unset($this->addedHere[$from]);
            $this->addedHere[$to] = true;
        } else {
            $loadedName = $this->renamedHere[$from] ?? $from;
            unset($this->renamedHere[$from]);
            if ($loadedName !== $to) {
                $this->renamedHere[$to] = $loadedName;
            }
        }
    }

    /**
     * @return array{name: string, sha1: string, size: int, original?: string}|null
     */
    private function entry(string $entryName): ?array
    {
        return isset($this->byName[$entryName]) ? $this->entries[$this->byName[$entryName]] : null;
    }

    private function index(): void
    {
        $this->byName = [];
        foreach ($this->entries as $position => $entry) {
            $this->byName[$entry['name']] = $position;
        }
    }

    private function writeFile(string $path, string $content, string $entryName): void
    {
        // A short name of its own: the name of the entry may already be as long as the file system allows
        $temporary = sprintf('%s/.editor-%s.tmp', dirname($path), bin2hex(random_bytes(4)));
        if (file_put_contents($temporary, $content) !== strlen($content) || !rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException(sprintf('The file "%s" of the working copy cannot be written.', $entryName));
        }
        clearstatcache(true, $path);
    }

    /**
     * Creates the folders of a new entry. A file where a folder must go means the list and the folder disagree.
     */
    private function makeFolders(string $path, string $entryName): void
    {
        $folder = dirname($path);
        if (is_dir($folder)) {
            return;
        }
        if (file_exists($folder) || !mkdir($folder, 0775, true)) {
            throw new EditorException(sprintf('The folder of "%s" cannot be created in the working copy.', $entryName));
        }
    }

    /**
     * Removes the folders of a removed or moved entry that are left empty, so that a file may take their name later.
     */
    private function removeEmptyFolders(string $entryName): void
    {
        foreach (EpubWorkspace::foldersOf($entryName) as $folder) {
            $path = $this->dir . '/' . $folder;
            // rmdir() refuses a folder that is not empty: that is the check
            if (!is_dir($path) || !@rmdir($path)) {
                return;
            }
        }
    }

    private static function nfc(string $name): string
    {
        $normalized = \Normalizer::normalize($name, \Normalizer::FORM_C);

        return $normalized === false ? $name : $normalized;
    }
}
