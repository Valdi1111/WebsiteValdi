<?php

namespace App\ElementagamesBundle\Model\Pull;

use App\ElementagamesBundle\Service\SilverPalaceService;

/**
 * The records of one banner (pool id) of an export file, with what the merge needs to know about them.
 */
final readonly class ImportedPullBanner
{
    /**
     * @param string                   $poolId     Pool id of the banner, always a string ("1001", "unknown")
     * @param string                   $name       Display name of the banner
     * @param bool                     $complete   Whether the exporter downloaded the whole history of the banner
     *                                             (last_download_complete, and its count matching its records)
     * @param int                      $total      Records listed in the file for the banner (malformed ones included)
     * @param list<ImportedPullRecord> $records    Valid records, newest first
     * @param int                      $malformed  Records left out because a field could not be read
     * @param string|null              $error      Why the whole banner cannot be imported (nothing of it is written)
     * @param list<string>             $warnings   User-facing notes about the banner
     */
    public function __construct(
        public string $poolId,
        public string $name,
        public bool $complete,
        public int $total,
        public array $records = [],
        public int $malformed = 0,
        public ?string $error = null,
        public array $warnings = [],
    ) {
    }

    /**
     * Whether stored rows of the period the banner covers may be deleted: only a complete download whose records
     * were all read is the whole truth for that period. Never for the "unknown" pool: it may be a different banner
     * from one file to the next, so its rows of a period are not those of another file.
     */
    public function isAuthoritative(): bool
    {
        return $this->complete && $this->malformed === 0 && $this->error === null && $this->poolId !== SilverPalaceService::POOL_UNKNOWN;
    }
}
