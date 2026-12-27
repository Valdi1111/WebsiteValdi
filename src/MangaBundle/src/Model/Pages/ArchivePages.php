<?php

namespace App\MangaBundle\Model\Pages;

use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\MangaFile;
use App\MangaBundle\Model\NaturalOrder;

/**
 * The images of a .cbz or .zip file, inner folders included, by their path in natural order. Opening it reads only the
 * directory at the end of the file. An entry is read by its index and never written to the disk, whatever its path.
 */
final readonly class ArchivePages implements PartPages
{
    /**
     * @param list<array{index: int, name: string, size: int, crc: int}> $pages
     */
    private function __construct(
        private \ZipArchive $zip,
        private array       $pages,
        private string      $version,
        private bool        $documents,
    ) {
    }

    /**
     * @throws MangaException
     */
    public static function read(string $file): self
    {
        $stat = @stat($file);
        // ZipArchive takes an empty file for a new archive
        if ($stat === false || $stat['size'] === 0) {
            throw MangaException::unreadable('The file is empty or cannot be read.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
            throw MangaException::unreadable('The file is not a readable zip archive.');
        }

        $pages = [];
        $documents = false;
        for ($index = 0; $index < $zip->numFiles; ++$index) {
            $entry = $zip->statIndex($index);
            if ($entry === false || str_ends_with($entry['name'], '/') || MangaFile::isHidden($entry['name'])) {
                continue;
            }
            $documents = $documents || MangaFile::isDocument($entry['name']);
            if (!MangaFile::isImage($entry['name'])) {
                continue;
            }
            if ($entry['encryption_method'] !== \ZipArchive::EM_NONE) {
                throw MangaException::unreadable('The archive is protected by a password.');
            }
            $pages[] = ['index' => $index, 'name' => $entry['name'], 'size' => $entry['size'], 'crc' => $entry['crc']];
        }

        return new self(
            $zip,
            NaturalOrder::sort($pages, static fn (array $page): string => $page['name']),
            dechex($stat['mtime']) . '-' . dechex($stat['size']),
            $documents,
        );
    }

    /**
     * Whether it also holds books or other archives (.epub, .cbz): it is then not a list of pages.
     */
    public function hasDocuments(): bool
    {
        return $this->documents;
    }

    public function count(): int
    {
        return count($this->pages);
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getPageSize(int $page): int
    {
        return $this->pages[$page - 1]['size'];
    }

    public function getPageHash(int $page): string
    {
        return dechex($this->pages[$page - 1]['crc']) . '-' . dechex($this->pages[$page - 1]['size']);
    }

    public function open(int $page)
    {
        return @$this->zip->getStreamIndex($this->pages[$page - 1]['index'])
            ?: throw MangaException::unreadable('This page cannot be read from the archive.');
    }
}
