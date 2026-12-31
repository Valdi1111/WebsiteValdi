<?php

namespace App\CoreBundle\Message\FileManager;

use App\CoreBundle\Model\Activity\ActivitySite;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Extracts a .zip file of a file manager next to it. The state of its run is in ExtractProgress.
 */
#[AsMessage('files_async')]
final readonly class ExtractArchiveMessage implements FilesOperationInterface
{
    /**
     * @param array{id: int, name: string}|null $library
     * @param string                            $folder  the root of the file manager, on the server
     * @param string                            $archive its path in the root
     */
    public function __construct(
        public string       $id,
        public ActivitySite $site,
        public ?array       $library,
        public string       $address,
        public string       $folder,
        public string       $archive,
    ) {
    }
}
