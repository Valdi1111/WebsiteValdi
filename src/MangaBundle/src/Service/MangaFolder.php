<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Flysystem\SharedFolderAdapter;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\MangaFile;
use App\MangaBundle\Model\NaturalOrder;
use App\MangaBundle\Model\Pages\ArchivePages;
use App\MangaBundle\Model\Pages\FolderPages;
use App\MangaBundle\Model\Pages\PartPages;
use App\MangaBundle\Model\PartType;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;

/**
 * The folder of a library, with one folder per series.
 */
readonly class MangaFolder
{
    /**
     * The real path of the folder.
     *
     * @throws MangaException when it is not there
     */
    public function getRoot(Library $library): string
    {
        $root = realpath($library->getBasePath());
        if ($root === false || !is_dir($root)) {
            throw MangaException::unavailable();
        }

        return $root;
    }

    /**
     * The names of the folders of the series, also the ignored ones, in natural order.
     *
     * @return list<string>
     *
     * @throws MangaException
     */
    public function listSeries(Library $library): array
    {
        $names = [];
        try {
            $entries = new \RecursiveDirectoryIterator($this->getRoot($library), \FilesystemIterator::SKIP_DOTS);
            foreach ($entries as $entry) {
                if (!MangaFile::isHidden($entry->getFilename()) && $entries->hasChildren()) {
                    $names[] = $entry->getFilename();
                }
            }
        } catch (\UnexpectedValueException) {
            throw MangaException::unavailable();
        }

        return NaturalOrder::sort($names, static fn (string $name): string => $name);
    }

    /**
     * To write in the folder. It is shared by several users through a group, and so are the files written this way.
     *
     * @throws MangaException when the folder is not there: it is never created
     */
    public function getFilesystem(Library $library): Filesystem
    {
        return new Filesystem(
            new SharedFolderAdapter($this->getRoot($library), new PortableVisibilityConverter(filePublic: 0664, directoryPublic: 02775), SharedFolderAdapter::SKIP_LINKS),
            [Config::OPTION_VISIBILITY => 'public', Config::OPTION_DIRECTORY_VISIBILITY => 'public'],
        );
    }

    /**
     * Whether a path below the folder is there, and no link leads out of it on the way.
     */
    public static function contains(string $root, string $path): bool
    {
        return $path !== '' && realpath($root . '/' . $path) === $root . '/' . $path;
    }

    /**
     * The pages of a part, as they are on the disk now.
     *
     * @throws MangaException
     */
    public function openPart(Part $part): PartPages
    {
        $series = $part->getSeries();
        $root = $this->getRoot($series->getLibrary());
        $path = realpath(rtrim($root . '/' . $series->getPath() . '/' . $part->getPath(), '/'));
        // A folder may have become a link to another place since the scan
        if ($path === false || !str_starts_with($path, $root . '/')) {
            throw MangaException::notFound(sprintf('%s is no longer in the library: it was moved, renamed or deleted.', $part->getLabel()));
        }

        return $part->getType() === PartType::Folder ? FolderPages::read($path) : ArchivePages::read($path);
    }
}
