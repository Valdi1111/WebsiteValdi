<?php

namespace App\AnimeBundle\Service;

use App\AnimeBundle\Exception\LibraryUnavailableException;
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
     * The folder of the films library is checked at every call and never created (the local adapter would create a
     * missing root): see LibraryRoots::existingRoot().
     *
     * @throws LibraryUnavailableException for the films library when it is not configured or its folder is missing
     */
    public function of(Library $library): Filesystem
    {
        $root = $this->roots->existingRoot($library);

        return $this->filesystems[$library->value] ??= new Filesystem(new SharedFolderAdapter(
            $root,
            new PortableVisibilityConverter(filePublic: 0664, directoryPublic: 02775),
            // A link in a folder must not make the listing of its partial files fail
            linkHandling: SharedFolderAdapter::SKIP_LINKS,
        ));
    }
}
