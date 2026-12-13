<?php

namespace App\AnimeBundle\Model\Library;

/**
 * The two roots of the anime files: the series library (ANIME_BASE_FOLDER, with the temp folder) and the films library
 * (ANIME_FILM_FOLDER, optional). A folder of a record or a season folder is relative to the root of its library.
 */
enum Library: string
{
    /** ANIME_BASE_FOLDER: the series, and the temp folder where downloads without season folder go */
    case series = 'series';
    /** ANIME_FILM_FOLDER: one "Title (Year)" folder per film, no .plexmatch */
    case films = 'films';

    public function label(): string
    {
        return match ($this) {
            self::series => 'Series library',
            self::films => 'Films library',
        };
    }

    /**
     * A folder (or a file in it) for messages: as it is in the series library, prefixed with "Films library:" in the
     * films one, where the same relative path means another place.
     */
    public function display(?string $folder, ?string $name = null): string
    {
        $path = rtrim((string) $folder, '/') . ($name === null ? '' : '/' . $name);
        $path = $path === '' ? '/' : $path;

        return $this === self::series ? $path : $this->label() . ': ' . $path;
    }
}
