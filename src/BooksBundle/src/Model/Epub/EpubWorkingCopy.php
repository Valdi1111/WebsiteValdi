<?php

namespace App\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubReadException;

/**
 * The working copy of an EPUB in the editor: the folder where its entries were extracted (EpubWorkspace), and the
 * list of those entries, in their zip order, with the sha1 they had when extracted or last saved.
 *
 * Every name asked from outside is looked up in that list (resolve()): a path is never built from what the browser
 * sent, so nothing outside the folder, nor a file the EPUB did not have, can be read or written.
 */
final class EpubWorkingCopy implements EpubEntryReader
{
    /** @var array<string, array{name: string, sha1: string, size: int}> entries by exact name */
    private readonly array $byName;

    /** @var array<string, true> entries written through this object (write()), by exact name */
    private array $written = [];

    /**
     * @param list<array{name: string, sha1: string, size: int}> $entries
     */
    public function __construct(private readonly string $dir, private readonly array $entries)
    {
        $byName = [];
        foreach ($entries as $entry) {
            $byName[$entry['name']] = $entry;
        }
        $this->byName = $byName;
    }

    /**
     * The folder of the entries, without a trailing slash.
     */
    public function getDir(): string
    {
        return $this->dir;
    }

    /**
     * @return list<array{name: string, sha1: string, size: int}>
     */
    public function getEntries(): array
    {
        return $this->entries;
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
     * The sha1 the entry had when extracted or last saved.
     */
    public function getOriginalSha1(string $entryName): ?string
    {
        return $this->byName[$entryName]['sha1'] ?? null;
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
     * Entries whose file differs from the one extracted or last saved (or is missing), in zip order.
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
            // Same size: only the content can tell
            if ($size !== $entry['size'] || sha1_file($path) !== $entry['sha1']) {
                $modified[] = $entry['name'];
            }
        }

        return $modified;
    }

    /**
     * The entries as they are now on disk (same names and order, current sha1 and size): what a Save writes.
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
        // A short name of its own: the name of the entry may already be as long as the file system allows
        $temporary = sprintf('%s/.editor-%s.tmp', dirname($path), bin2hex(random_bytes(4)));
        if (file_put_contents($temporary, $content) !== strlen($content) || !rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException(sprintf('The file "%s" of the working copy cannot be written.', $entryName));
        }
        clearstatcache(true, $path);
        $this->written[$entryName] = true;
    }

    /**
     * The entries written through this object (write()), in the order of their first write: what a change made on
     * the server (BookEditor::change()) reports to the open tabs.
     *
     * @return list<string>
     */
    public function getWrittenNames(): array
    {
        return array_keys($this->written);
    }

    private static function nfc(string $name): string
    {
        $normalized = \Normalizer::normalize($name, \Normalizer::FORM_C);

        return $normalized === false ? $name : $normalized;
    }
}
