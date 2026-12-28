<?php

namespace App\MangaBundle\Model;

/**
 * What a part is when its name does not say it ("012.cbz"). A library has one, and a series can have its own.
 */
enum PlainNumber: string
{
    /** By the file: a volume for a .cbz, else a chapter */
    case Automatic = 'auto';
    case Chapter = 'chapter';
    case Volume = 'volume';

    public function kind(string $path): PartKind
    {
        return match ($this) {
            self::Automatic => str_ends_with(strtolower($path), '.cbz') ? PartKind::Volume : PartKind::Chapter,
            self::Chapter => PartKind::Chapter,
            self::Volume => PartKind::Volume,
        };
    }
}
