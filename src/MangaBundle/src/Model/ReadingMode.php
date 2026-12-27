<?php

namespace App\MangaBundle\Model;

enum ReadingMode: string
{
    /** Chosen by the shape of the pages of each part: see fromPages() */
    case Automatic = 'auto';
    /** One page or two at a time, from right to left (manga) */
    case RightToLeft = 'rtl';
    /** One page or two at a time, from left to right */
    case LeftToRight = 'ltr';
    /** The pages one below the other, without gaps (manhwa) */
    case Vertical = 'vertical';

    /** A printed page is about 1.5 times as high as wide, a strip of a manhwa from 2 times up */
    private const float STRIP_RATIO = 1.9;

    /**
     * What "automatic" means for these pages: vertical when at least half of them are strips, else right to left.
     *
     * @param list<array{width: ?int, height: ?int}> $pages the pages without a known size do not count
     */
    public static function fromPages(array $pages): self
    {
        $known = array_filter($pages, static fn (array $page): bool => $page['width'] > 0);
        $strips = array_filter($known, static fn (array $page): bool => $page['height'] / $page['width'] >= self::STRIP_RATIO);

        return $strips !== [] && count($strips) * 2 >= count($known) ? self::Vertical : self::RightToLeft;
    }
}
