<?php

namespace App\CoreBundle\Message\FileManager;

use App\CoreBundle\Model\Activity\ActivitySite;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Copies files of a file manager into one of its folders, and deletes the originals of a move: one "Paste" of the page,
 * without the files that the request has renamed. The state of its run is in PasteProgress.
 */
#[AsMessage('files_async')]
final readonly class PasteFilesMessage implements FilesOperationInterface
{
    /**
     * @param array{id: int, name: string}|null $library
     * @param string                            $folder      the root of the file manager, on the server
     * @param string                            $fileManager its key (FileManagerTrait::getFileManagerKey())
     * @param array<string, int>                $files       their size, by their path in the root
     * @param string                            $to          the folder they go to, in the root
     * @param int                               $disk        the one that folder is on (FileMover::diskOf())
     */
    public function __construct(
        public string       $id,
        public ActivitySite $site,
        public ?array       $library,
        public string       $address,
        public string       $folder,
        public string       $fileManager,
        public bool         $move,
        public array        $files,
        public string       $to,
        public int          $disk,
    ) {
    }
}
