<?php

namespace App\MangaBundle\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Convert the first of these parts to .cbz. The others go in a new message at the end of the queue, so the other tasks of
 * the worker get their turn.
 */
#[AsMessage('operations_async')]
final readonly class ConvertPartsMessage
{
    /**
     * @param string    $conversionId the id of the run in ConversionProgress
     * @param list<int> $parts        the ids of the ones that are left
     */
    public function __construct(
        public int    $libraryId,
        public string $conversionId,
        public array  $parts,
    ) {
    }
}
