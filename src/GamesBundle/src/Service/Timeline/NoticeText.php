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
     * The sentences before a heading, which say what the event is about. The greetings, the titles and the links to click
     * have no full stop.
     *
     * @param list<string> $lines
     * @param string       $heading pattern of the words of the heading, without delimiters
     */
    public static function before(array $lines, string $heading): ?string
    {
        $end = array_find_key($lines, static fn (string $line): bool => (bool) preg_match('~^[^\w"]*(?:' . $heading . ')~iu', $line));

        return self::sentences(array_slice($lines, 0, $end));
    }

    /**
     * @param list<string> $lines
     */
    public static function sentences(array $lines): ?string
    {
        $lines = array_map(static fn (string $line): string => trim(preg_replace(['~https?://\S+~', '~^[●•◆✧✦■]\s*~u'], '', $line)), $lines);

        return implode(' ', array_filter($lines, static fn (string $line): bool => (bool) preg_match('~[.!?\~…]["”)]?$~u', $line))) ?: null;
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
