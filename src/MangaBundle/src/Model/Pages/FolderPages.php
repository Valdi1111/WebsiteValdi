<?php

namespace App\MangaBundle\Model\Pages;

use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\MangaFile;
use App\MangaBundle\Model\NaturalOrder;

/**
 * The images right inside a folder, by name in natural order. Symbolic links are left out: they may lead anywhere.
 */
final readonly class FolderPages implements PartPages
{
    /**
     * @param list<array{path: string, size: int, modified: int}> $pages
     */
    private function __construct(private array $pages, private string $version)
    {
    }

    /**
     * @throws MangaException
     */
    public static function read(string $folder): self
    {
        $pages = [];
        try {
            foreach (new \FilesystemIterator($folder) as $file) {
                $name = $file->getFilename();
                if (MangaFile::isImage($name) && !MangaFile::isHidden($name) && !$file->isLink() && $file->isFile()) {
                    $pages[] = ['path' => $file->getPathname(), 'size' => $file->getSize(), 'modified' => $file->getMTime()];
                }
            }
        } catch (\RuntimeException) {
            throw MangaException::unreadable('The folder cannot be read.');
        }

        // An image that is written over does not change the time of its folder
        $modified = max((int) filemtime($folder), ...array_column($pages, 'modified'));

        return new self(
            NaturalOrder::sort($pages, static fn (array $page): string => basename($page['path'])),
            dechex($modified) . '-' . dechex(array_sum(array_column($pages, 'size'))),
        );
    }

    public function count(): int
    {
        return count($this->pages);
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    /**
     * The bytes of all the pages.
     */
    public function getSize(): int
    {
        return array_sum(array_column($this->pages, 'size'));
    }

    public function getPageSize(int $page): int
    {
        return $this->pages[$page - 1]['size'];
    }

    public function getPageHash(int $page): string
    {
        return dechex($this->pages[$page - 1]['modified']) . '-' . dechex($this->pages[$page - 1]['size']);
    }

    public function open(int $page)
    {
        return @fopen($this->pages[$page - 1]['path'], 'r')
            ?: throw MangaException::unreadable('This page cannot be read from the folder.');
    }
}
