<?php

namespace App\AnimeBundle\Service;

use App\CoreBundle\Flysystem\SharedFolderAdapter;
use League\Flysystem\Filesystem;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The anime library (ANIME_BASE_FOLDER) through Flysystem: the download worker moves a finished redownload over the
 * old file, and the download manager checks and deletes files. Folders it creates get 02775.
 *
 * The library is a shared folder (group "condivisi"): SharedFolderAdapter, so a file another user owns never makes
 * a write fail on its chmod(). Today no operation here sets a file's mode (a move keeps it), so this only guards the
 * writes and copies to come.
 */
class AnimeStorage extends Filesystem
{

    public function __construct(
        #[Autowire(param: 'anime.base_folder')]
        private readonly string $baseFolder
    )
    {
        $adapter = new SharedFolderAdapter($this->baseFolder, new PortableVisibilityConverter(filePublic: 0664, directoryPublic: 02775));
        parent::__construct($adapter);
    }

}
