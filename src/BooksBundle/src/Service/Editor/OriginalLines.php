<?php

namespace App\BooksBundle\Service\Editor;

/**
 * A file's own lines put back into a new text of it wherever the new line says the same in another form. A text
 * written again by DOM or by Mend's serializer differs from a Calibre or Sigil file on almost every line ("<br />"
 * becomes "<br/>", "&nbsp;" becomes "&#160;", every character reference its character, ">" in text "&gt;"): with
 * the lines kept, the file and its diff show only what really changed. Used by Mend (XhtmlMender) and by every XML
 * file the editor changes on the server (EpubXmlFile).
 *
 * The lines are matched in order (LineDiff) on a key where those forms are one (key()); the lines of the file that
 * match none are dropped, the new lines that match none are kept. The caller checks the result: a line that matches
 * is the same only as XML text, not inside a comment or a CDATA section.
 */
final class OriginalLines
{
    /** Most lines inserted or deleted between the file and its new text (LineDiff's memory): past it, nothing is kept */
    public const int MAX_EDITS = 500;

    /** @var array<string, string>|null XHTML's named entities but the five of XML ("&nbsp;" => U+00A0...) */
    private static ?array $xhtmlCharacters = null;

    /**
     * The new text with the file's own line in place of every new line that says the same, or null when the two
     * differ by more than $maxEdits lines. Both texts have "\n" line breaks (EpubText's text).
     *
     * @param bool $namedEntities whether XHTML's named entities are characters in the file (under an XHTML DOCTYPE)
     */
    public static function keep(string $original, string $changed, bool $namedEntities, int $maxEdits = self::MAX_EDITS): ?string
    {
        $originalLines = explode("\n", $original);
        $changedLines = explode("\n", $changed);
        $pairs = LineDiff::matches(
            array_map(static fn (string $line): string => self::key($line, $namedEntities), $originalLines),
            array_map(static fn (string $line): string => self::key($line, $namedEntities), $changedLines),
            $maxEdits,
        );
        if ($pairs === null) {
            return null;
        }

        $lines = [];
        $next = 0;
        foreach ($pairs as [$i, $j]) {
            array_push($lines, ...array_slice($changedLines, $next, $j - $next));
            $lines[] = $originalLines[$i];
            $next = $j + 1;
        }
        array_push($lines, ...array_slice($changedLines, $next));

        return implode("\n", $lines);
    }

    /**
     * A line with the forms that mean the same made one, each of them well-formed in the file:
     * - " />" and "/>" ending an empty element;
     * - "&gt;" and ">" (but after "]]", where ">" must be escaped);
     * - a character reference and its character, but for the five XML escapes (&#38; is "&amp;", not "&") and the
     *   characters XML forbids;
     * - an XHTML named entity and its character, when the file has an XHTML DOCTYPE ($namedEntities).
     */
    private static function key(string $line, bool $namedEntities): string
    {
        $line = preg_replace('~\s+/>~', '/>', $line) ?? $line;
        $line = preg_replace('/(?<!\]\])&gt;/', '>', $line) ?? $line;

        return preg_replace_callback('/&(#[0-9]{1,7}|#[xX][0-9a-fA-F]{1,6}|[A-Za-z][A-Za-z0-9]{1,31});/', static function (array $match) use ($namedEntities): string {
            $reference = $match[1];
            if ($reference[0] !== '#') {
                return $namedEntities ? (self::xhtmlCharacters()[$match[0]] ?? $match[0]) : $match[0];
            }
            $code = $reference[1] === 'x' || $reference[1] === 'X' ? (int) hexdec(substr($reference, 2)) : (int) substr($reference, 1);
            $xmlCharacter = $code === 0x9 || $code === 0xA || $code === 0xD || ($code >= 0x20 && $code <= 0xD7FF)
                || ($code >= 0xE000 && $code <= 0xFFFD) || ($code >= 0x10000 && $code <= 0x10FFFF);

            return $xmlCharacter && !in_array($code, [0x22, 0x26, 0x27, 0x3C, 0x3E], true) ? mb_chr($code, 'UTF-8') : $match[0];
        }, $line) ?? $line;
    }

    /**
     * @return array<string, string>
     */
    private static function xhtmlCharacters(): array
    {
        if (self::$xhtmlCharacters === null) {
            self::$xhtmlCharacters = [];
            foreach (get_html_translation_table(HTML_ENTITIES, ENT_QUOTES | ENT_XHTML, 'UTF-8') as $character => $entity) {
                if (!in_array($character, ['&', '<', '>', '"', "'"], true)) {
                    self::$xhtmlCharacters[$entity] = (string) $character;
                }
            }
        }

        return self::$xhtmlCharacters;
    }
}
