<?php

namespace App\KurogamesBundle\Model\Pull;

/**
 * Outcome of the merge of the records of one banner type.
 */
final readonly class ConveneMergeResult
{
    /**
     * @param int          $imported Records stored
     * @param int          $skipped  Records already stored, or left out at the old edge of the history window
     * @param list<string> $warnings
     */
    public function __construct(
        public int $imported = 0,
        public int $skipped = 0,
        public array $warnings = [],
    ) {
    }
}
