<?php

namespace App\MangaBundle\Model;

/**
 * How the pages of a series show. A library has one, and a series can have its own.
 */
enum ReadingMode: string
{
    /** Of a series: the one of its library. Of a library: chosen for each part, see fromPages() */
    case Automatic = 'auto';
    /** One at a time, or two */
    case Pages = 'pages';
    /** One below the other, without gaps (manhwa) */
    case Strip = 'strip';

    /** A printed page is about 1.5 times as high as wide, a strip of a manhwa from 2 times up */
    private const float STRIP_RATIO = 1.9;

    /**
     * What "automatic" means for these pages: a strip when at least half of them are strips.
     *
     * @param list<array{width: ?int, height: ?int}> $pages the ones without a known size do not count
     */
    public static function fromPages(array $pages): self
    {
        $known = array_filter($pages, static fn (array $page): bool => $page['width'] > 0);
        $strips = array_filter($known, static fn (array $page): bool => $page['height'] / $page['width'] >= self::STRIP_RATIO);

        return $strips !== [] && count($strips) * 2 >= count($known) ? self::Strip : self::Pages;
    }
}
