<?php

namespace App\MangaBundle\Model;

/**
 * Where the next page of a series is. A library has one, and a series can have its own. In a strip it is only the
 * direction of the progress bar and of the buttons for the parts.
 */
enum ReadingDirection: string
{
    /** Of a series: the one of its library. Of a library: chosen for each part, see fromSeries() */
    case Automatic = 'auto';
    case RightToLeft = 'rtl';
    case LeftToRight = 'ltr';

    /**
     * What "automatic" means: pages go from right to left, but the ones of a manhwa and a strip from left to right. A
     * manhua can go both ways, by its edition.
     *
     * @param ?string $type see SeriesMetadata::getType(), or else the one of the library
     */
    public static function fromSeries(ReadingMode $mode, ?string $type): self
    {
        return $mode === ReadingMode::Strip || $type === 'manhwa' ? self::LeftToRight : self::RightToLeft;
    }
}
