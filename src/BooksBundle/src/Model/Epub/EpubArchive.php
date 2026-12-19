<?php

namespace App\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EpubReadException;

/**
 * Read-only access to the entries of an .epub file (a zip archive).
 *
 * Entries are read whole, so every read is capped: an entry declaring a larger uncompressed size is refused before it
 * is inflated (a zip bomb would otherwise fill the memory).
 */
class EpubArchive implements EpubEntryReader
{
    /** Default cap for XML entries (container.xml, the package document, XHTML pages) */
    public const int MAX_TEXT_BYTES = 8 * 1024 * 1024;

    private function __construct(private readonly \ZipArchive $zip, private readonly string $path)
    {
    }

    public static function open(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new EpubReadException(sprintf('EPUB file "%s" does not exist or is not readable.', $path));
        }
        $zip = new \ZipArchive();
        $result = $zip->open($path, \ZipArchive::RDONLY);
        if ($result !== true) {
            throw new EpubReadException(sprintf('EPUB file "%s" is not a readable zip archive (code %d).', $path, $result));
        }

        return new self($zip, $path);
    }

    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Whether the entry exists, with its exact name or, as some EPUBs reference it, with a different letter case.
     */
    public function has(string $name): bool
    {
        return $this->locate($name) !== null;
    }

    /**
     * Content of an entry, or null when it does not exist.
     *
     * @throws EpubReadException when the entry is larger than $maxBytes once uncompressed, or cannot be read
     */
    public function read(string $name, int $maxBytes = self::MAX_TEXT_BYTES): ?string
    {
        $index = $this->locate($name);
        if ($index === null) {
            return null;
        }
        $stat = $this->zip->statIndex($index);
        if ($stat === false) {
            return null;
        }
        if ($stat['size'] > $maxBytes) {
            throw new EpubReadException(sprintf('EPUB entry "%s" is too large (%d bytes, at most %d).', $name, $stat['size'], $maxBytes));
        }
        $content = $this->zip->getFromIndex($index);
        if ($content === false) {
            throw new EpubReadException(sprintf('EPUB entry "%s" cannot be read.', $name));
        }

        return $content;
    }

    /**
     * CRC-32 of an entry, as the zip directory records it: changes when its content changes. Null when it does not exist.
     */
    public function getCrc(string $name): ?int
    {
        $index = $this->locate($name);
        $stat = $index === null ? false : $this->zip->statIndex($index);

        return $stat === false ? null : $stat['crc'];
    }

    /**
     * Name of the entry as stored in the archive (its letter case may differ from the one asked).
     */
    public function getRealName(string $name): ?string
    {
        $index = $this->locate($name);

        return $index === null ? null : ($this->zip->getNameIndex($index) ?: null);
    }

    /**
     * How many entries the central directory lists (folder entries included): what a caller checks before
     * getEntries() lists them all.
     */
    public function countEntries(): int
    {
        return $this->zip->numFiles;
    }

    /**
     * The entries in zip order, as the central directory describes them, nothing inflated: the name (a folder entry
     * ends with "/"), the size once uncompressed as the entry's header declares it, the CRC-32 the zip records, and
     * the encryption method (ZipArchive::EM_NONE when the entry is not encrypted). The names are not checked here:
     * a caller that writes or serves entries checks them as the extraction does (EpubWorkspace::checkEntryName()).
     *
     * @return list<array{name: string, size: int, crc: int, encryption_method: int}>
     *
     * @throws EpubReadException when an entry of the directory cannot be read
     */
    public function getEntries(): array
    {
        $entries = [];
        for ($index = 0; $index < $this->zip->numFiles; $index++) {
            $stat = $this->zip->statIndex($index, \ZipArchive::FL_UNCHANGED);
            if ($stat === false) {
                throw new EpubReadException(sprintf('Entry %d of the zip cannot be read.', $index));
            }
            $entries[] = [
                'name' => (string) $stat['name'],
                'size' => (int) $stat['size'],
                'crc' => (int) $stat['crc'],
                'encryption_method' => (int) ($stat['encryption_method'] ?? \ZipArchive::EM_NONE),
            ];
        }

        return $entries;
    }

    public function close(): void
    {
        $this->zip->close();
    }

    private function locate(string $name): ?int
    {
        if ($name === '') {
            return null;
        }
        $index = $this->zip->locateName($name);
        if ($index === false) {
            $index = $this->zip->locateName($name, \ZipArchive::FL_NOCASE);
        }

        return $index === false ? null : $index;
    }
}
