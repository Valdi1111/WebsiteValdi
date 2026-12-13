<?php

namespace App\BooksBundle\Model\Epub;

/**
 * The text of a file of the working copy as the editor shows it, for the changes made on the server (Mend, Replace
 * all, a rename with its references...): the same rules as the editor page's (TextFileEditor.jsx), so a file
 * changed on the server keeps what a file changed in the browser keeps.
 * - The text has "\n" line breaks and no byte order mark: what the user sees, and what patterns are applied to.
 * - encode() puts back the byte order mark the file had, and "\r\n" line breaks when it had any.
 * - A file whose bytes are not UTF-8 has no text (decode() gives null): the editor shows it read-only, and a change
 *   on the server leaves it as it is too.
 */
final readonly class EpubText
{
    private const string BOM = "\u{FEFF}";

    private function __construct(public string $text, public bool $bom, public bool $crlf)
    {
    }

    /**
     * The text of a file's bytes, or null when they are not UTF-8.
     */
    public static function decode(string $bytes): ?self
    {
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            return null;
        }
        $bom = str_starts_with($bytes, self::BOM);
        if ($bom) {
            $bytes = substr($bytes, strlen(self::BOM));
        }

        return new self(preg_replace('/\r\n?/', "\n", $bytes) ?? $bytes, $bom, str_contains($bytes, "\r\n"));
    }

    /**
     * The bytes to write for a new text of the same file: its byte order mark and line breaks put back.
     */
    public function encode(string $text): string
    {
        $text = preg_replace('/\r\n?/', "\n", $text) ?? $text;

        return ($this->bom ? self::BOM : '') . ($this->crlf ? str_replace("\n", "\r\n", $text) : $text);
    }
}
