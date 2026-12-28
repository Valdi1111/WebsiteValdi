<?php

namespace App\MangaBundle\Model;

/**
 * What a library holds, as an admin says. The values other than "mixed" are the types of MangaBaka
 * (SeriesMetadata::getType()).
 */
enum LibraryContent: string
{
    case Mixed = 'mixed';
    case Manga = 'manga';
    case Manhwa = 'manhwa';
    case Manhua = 'manhua';

    /**
     * Whether a series of this type can be in the library.
     */
    public function accepts(?string $type): bool
    {
        return $this === self::Mixed || $type === $this->value;
    }

    /**
     * The type of every series of the library, null when they are mixed.
     */
    public function type(): ?string
    {
        return $this === self::Mixed ? null : $this->value;
    }
}
