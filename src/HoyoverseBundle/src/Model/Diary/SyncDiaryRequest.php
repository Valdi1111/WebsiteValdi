<?php

namespace App\HoyoverseBundle\Model\Diary;

/**
 * Body of POST .../diary/sync.
 */
final readonly class SyncDiaryRequest
{
    /**
     * @param string $period YYYY-MM, one of the months that HoYoLAB still has
     */
    public function __construct(
        public string $period,
    ) {
    }
}
