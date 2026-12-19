<?php

namespace App\BooksBundle\Model\Epub;

/**
 * Byte offsets of a file turned into the line and column the editor shows (README §6.8), for the tools that find
 * things in the bytes of a file (the reports of README §6.16): the text as EpubText gives it, so
 * - a byte order mark is not a column;
 * - "\r\n", a lone "\r" and "\n" are each one line break;
 * - lines and columns count from 1, the column in UTF-16 units of the line, as CodeMirror and openAt() count (an
 *   emoji is two).
 *
 * The starts of the lines are found once, so a file with thousands of positions is not read again for each. The column
 * of a position is counted from the last one asked when it is further on the same line, so positions asked in the
 * order of the file cost one pass over it, even on a page of megabytes written on one line.
 */
final class EpubTextPositions
{
    private const string BOM = "\u{FEFF}";

    /** @var list<int> the byte offset where each line starts, the first one after the byte order mark */
    private readonly array $lineStarts;

    /** @var array{int, int, int}|null the last position counted: [line index, offset, UTF-16 units from the line start] */
    private ?array $last = null;

    public function __construct(private readonly string $bytes)
    {
        $starts = [str_starts_with($bytes, self::BOM) ? strlen(self::BOM) : 0];
        if (preg_match_all('/\r\n?|\n/', $bytes, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [$break, $offset]) {
                $starts[] = $offset + strlen($break);
            }
        }
        $this->lineStarts = $starts;
    }

    /**
     * The line and column of a byte offset.
     *
     * @return array{int, int} [line, column], from 1
     */
    public function position(int $offset): array
    {
        $offset = max(0, min($offset, strlen($this->bytes)));
        $index = $this->lineIndex($offset);
        $start = $this->lineStarts[$index];
        // From the last position counted when it is on this line, before this one
        [$from, $units] = $this->last !== null && $this->last[0] === $index && $this->last[1] <= $offset && $this->last[1] >= $start
            ? [$this->last[1], $this->last[2]]
            : [$start, 0];
        $units += self::utf16Length(substr($this->bytes, $from, max(0, $offset - $from)));
        $this->last = [$index, $offset, $units];

        return [$index + 1, $units + 1];
    }

    /**
     * The line of a byte offset, from 1.
     */
    public function line(int $offset): int
    {
        return $this->lineIndex(max(0, min($offset, strlen($this->bytes)))) + 1;
    }

    /**
     * The index of the last line that starts at or before the offset.
     */
    private function lineIndex(int $offset): int
    {
        $low = 0;
        $high = count($this->lineStarts) - 1;
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            if ($this->lineStarts[$middle] <= $offset) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return $low;
    }

    /**
     * The length of UTF-8 bytes in UTF-16 units: one per character, two for a character outside the BMP. Bytes that
     * are not UTF-8 count one each.
     */
    public static function utf16Length(string $bytes): int
    {
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            return strlen($bytes);
        }

        return mb_strlen($bytes, 'UTF-8') + (int) preg_match_all('/[\xF0-\xF4]/', $bytes);
    }
}
