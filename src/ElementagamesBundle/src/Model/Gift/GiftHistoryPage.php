<?php

namespace App\ElementagamesBundle\Model\Gift;

/**
 * A page of the code redemption history, newest first.
 */
final readonly class GiftHistoryPage
{
    /**
     * @param list<GiftRedemption> $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $page,
        public int $limit,
    ) {
    }
}
