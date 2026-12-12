<?php

namespace App\AnimeBundle\Service;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\CoreBundle\Flysystem\SharedFolderAdapter;
use League\Flysystem\Filesystem;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;

/**
 * The anime libraries through Flysystem, one filesystem per library (LibraryRoots): the download worker moves a
 * finished redownload over the old file, and the download manager checks and deletes files. Folders it creates get
 * 02775.
 *
 * The libraries are shared folders (group "condivisi"): SharedFolderAdapter, so a file another user owns never makes
 * a write fail on its chmod(). Today no operation here sets a file's mode (a move keeps it), so this only guards the
 * writes and copies to come.
 */
class AnimeStorage
{
    /** @var array<string, Filesystem> */
    private array $filesystems = [];

    public function __construct(
        private readonly LibraryRoots $roots,
    ) {
    }

    /**
     * The filesystem of a library, paths relative to its root ("/Show/Stagione 1/file.mp4").
     *
     * @throws \LogicException for the films library when ANIME_FILM_FOLDER is not set
     */
    public function of(Library $library): Filesystem
    {
        return $this->filesystems[$library->value] ??= new Filesystem(new SharedFolderAdapter(
            $this->roots->root($library),
            new PortableVisibilityConverter(filePublic: 0664, directoryPublic: 02775),
        ));
    }
}
