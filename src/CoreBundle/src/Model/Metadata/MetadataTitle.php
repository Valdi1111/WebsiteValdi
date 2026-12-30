<?php

namespace App\CoreBundle\Model\Metadata;

/**
 * Compares the name of a folder with the titles of MangaBaka: only the letters and the numbers count, because a folder
 * cannot have every character of a title ("Re:Zero") and is often written without the accents.
 */
final class MetadataTitle
{
    private const string BRACKETS = '/\([^()]*\)|\[[^\[\]]*]|\{[^{}]*}/u';

    /**
     * @return string empty for a name with neither letters nor numbers
     */
    public static function normalize(string $title): string
    {
        $title = (string) \Normalizer::normalize($title, \Normalizer::FORM_KD);
        // Only the accents of the Latin letters: in Japanese the same marks make another letter
        $title = (string) preg_replace('/(?<=\p{Latin})\p{Mn}+/u', '', $title);
        $title = mb_convert_case((string) \Normalizer::normalize($title, \Normalizer::FORM_KC), MB_CASE_FOLD);

        return (string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', str_replace(['&', '×'], ['and', 'x'], $title));
    }

    /**
     * What to search for a name: without what is in brackets (years, groups), unless there is nothing else.
     */
    public static function searchText(string $name): string
    {
        $text = trim((string) preg_replace(['/_/', self::BRACKETS, '/\s+/u'], ' ', $name));

        return self::normalize($text) === '' ? $name : $text;
    }
}
