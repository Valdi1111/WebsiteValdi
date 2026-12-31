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

    public function lock(string ...$fields): static;

    public function unlock(string $field): static;

    /**
     * The folder of its cover in CoverStore: "series/5".
     */
    public function getCoverFolder(): string;

    /**
     * @return string|null the path of the stored cover, for CoverStore and LiipImagine
     */
    public function getCoverPath(): ?string;

    public function getCoverVersion(): ?string;

    /**
     * @param ?string $version null only for the automatic cover, from the files
     */
    public function setCover(CoverSource $source, ?string $version = null): static;

    /**
     * Says everything that another row says, but what the row is about.
     *
     * @param static $other
     */
    public function copyFrom(self $other): static;

    /**
     * Takes what an admin changed in another row, with its locks. The title is not here.
     *
     * @param static $other
     * @param bool   $overwrite also the fields that an admin changed here
     */
    public function adopt(self $other, bool $overwrite = false): static;
}
