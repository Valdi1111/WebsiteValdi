<?php

namespace App\GamesBundle\Service\Timeline;

/**
 * Plain text of the in-game notices, which are HTML, or the markup of a game engine ("<Title1>...</>").
 */
final class NoticeText
{
    /**
     * @return list<string> the lines that have some text
     */
    public static function lines(string $markup): array
    {
        // HoYoverse escapes some of its tags twice
        $text = html_entity_decode(html_entity_decode($markup, ENT_QUOTES | ENT_HTML5), ENT_QUOTES | ENT_HTML5);
        $text = preg_replace(['~<br\s*/?>|</(?:p|div|li|ul|ol|tr|td|th|h\d)>~i', '~</?[a-z][^<>]*>|</>~i', '~[\h\x{200B}\x{FEFF}]+~u'], ["\n", '', ' '], $text) ?? '';

        return array_values(array_filter(array_map(trim(...), preg_split('/\R/u', $text) ?: []), static fn (string $line): bool => $line !== ''));
    }

    public static function line(string $markup): string
    {
        return implode(' ', self::lines($markup));
    }

    /**
     * What follows a heading, on its line or on the next one.
     *
     * @param list<string> $lines
     * @param string       $heading pattern of the words of the heading, without delimiters
     */
    public static function after(array $lines, string $heading): ?string
    {
        foreach ($lines as $i => $line) {
            // The signs around the words (✦Duration✦, 〓Event Duration〓, ● Duration) are not letters nor digits
            if (preg_match('~^[^\w"]*(?:' . $heading . ')(?:\s*[^\w\s"][^\w"]*(?<rest>.*))?$~iu', $line, $match)) {
                return ($match['rest'] ?? '') !== '' ? $match['rest'] : $lines[$i + 1] ?? null;
            }
        }

        return null;
    }
}
