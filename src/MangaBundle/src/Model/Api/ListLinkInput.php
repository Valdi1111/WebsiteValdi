<?php

namespace App\MangaBundle\Model\Api;

/**
 * Body of PUT /api/list/{tracker}/{id}/link.
 */
readonly class ListLinkInput
{
    public function __construct(
        /** The id of a shelf for a light novel, of a series for the others; null: the user owns none */
        public ?int $target = null,
    ) {
    }
}
