<?php

namespace App\CoreBundle\Model\Metadata;

/**
 * The row with the metadata of a series, or of a part of it: its locks and its cover (MetadataFieldsTrait).
 */
interface MetadataInterface
{
    /**
     * @return list<string>
     */
    public function getLockedFields(): array;

    /**
     * @param array<string> $fields the ones that cannot be locked are left out
     */
    public function setLockedFields(array $fields): static;
}
