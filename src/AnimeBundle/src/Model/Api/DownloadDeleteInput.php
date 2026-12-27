<?php

namespace App\AnimeBundle\Model\Api;

/**
 * Body of the route that deletes a download.
 */
readonly class DownloadDeleteInput
{
    public function __construct(
        /** Delete its file from the disk too; by default the file stays */
        public bool $deleteFile = false,
    ) {
    }
}
