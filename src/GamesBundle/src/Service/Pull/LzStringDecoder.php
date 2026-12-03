<?php

namespace App\GamesBundle\Service\Pull;

/**
 * Decoder for LZ-String (https://github.com/pieroxy/lz-string), the compression some fan-site trackers use for their
 * backup files (e.g. starrailstation.com).
 *
 * LZ-String works on UTF-16 code units: entries are kept as UTF-16BE byte strings (two bytes per unit) and converted
 * to UTF-8 once at the end, so characters outside the BMP (surrogate pairs, e.g. emoji) survive the round trip.
 */
class LzStringDecoder
{
    /** Default cap on the decompressed size: the output can grow far beyond the uploaded file. */
    public const int DEFAULT_MAX_OUTPUT_BYTES = 33554432; // 32 MiB of UTF-16

    /**
     * Counterpart of LZString.compressToUTF16(): every character of the input carries 15 bits, offset by 32.
     *
     * @return string|null the UTF-8 decompressed string, or null when the input is corrupt, empty or too large
     */
    public function decompressFromUtf16(string $compressed, int $maxOutputBytes = self::DEFAULT_MAX_OUTPUT_BYTES): ?string
    {
        if ($compressed === '' || !mb_check_encoding($compressed, 'UTF-8')) {
            return null;
        }

        // Read the code units straight from the UTF-16BE string (two bytes each): no per-character array in memory
        $utf16 = mb_convert_encoding($compressed, 'UTF-16BE', 'UTF-8');
        if (!is_string($utf16) || $utf16 === '') {
            return null;
        }

        $decoded = $this->decompress($utf16, 16384, $maxOutputBytes);
        if ($decoded === null || $decoded === '') {
            return null;
        }

        $utf8 = mb_convert_encoding($decoded, 'UTF-8', 'UTF-16BE');

        return is_string($utf8) ? $utf8 : null;
    }

    /**
     * Port of LZString._decompress() working on UTF-16BE byte strings.
     *
     * @param string $input the compressed characters as UTF-16BE (two bytes each), each one carrying its value + 32
     */
    private function decompress(string $input, int $resetValue, int $maxOutputBytes): ?string
    {
        $length = intdiv(strlen($input), 2);
        $valueAt = static fn (int $index): int => $index < $length
            ? ((ord($input[2 * $index]) << 8) | ord($input[2 * $index + 1])) - 32
            // Past the end JavaScript reads NaN, which yields 0 bits
            : 0;

        $dictionary = ["\0\0", "\0\1", "\0\2"];
        $enlargeIn = 4;
        $dictSize = 4;
        $numBits = 3;
        $result = [];
        $resultBytes = 0;

        $val = $valueAt(0);
        $position = $resetValue;
        $index = 1;

        $readBits = static function (int $count) use (&$val, &$position, &$index, $valueAt, $resetValue): int {
            $bits = 0;
            $maxPower = 1 << $count;
            $power = 1;
            while ($power !== $maxPower) {
                $bit = $val & $position;
                $position >>= 1;
                if ($position === 0) {
                    $position = $resetValue;
                    $val = $valueAt($index++);
                }
                if ($bit > 0) {
                    $bits |= $power;
                }
                $power <<= 1;
            }

            return $bits;
        };

        $c = match ($readBits(2)) {
            0 => pack('n', $readBits(8)),
            1 => pack('n', $readBits(16)),
            default => null,
        };
        if ($c === null) {
            return '';
        }

        $dictionary[3] = $c;
        $w = $c;
        $result[] = $c;
        $resultBytes += 2;

        while (true) {
            if ($index > $length) {
                return null;
            }

            $code = $readBits($numBits);
            switch ($code) {
                case 0:
                    $dictionary[$dictSize++] = pack('n', $readBits(8));
                    $code = $dictSize - 1;
                    $enlargeIn--;
                    break;
                case 1:
                    $dictionary[$dictSize++] = pack('n', $readBits(16));
                    $code = $dictSize - 1;
                    $enlargeIn--;
                    break;
                case 2:
                    return implode('', $result);
            }

            if ($enlargeIn === 0) {
                $enlargeIn = 1 << $numBits;
                $numBits++;
            }

            if (isset($dictionary[$code])) {
                $entry = $dictionary[$code];
            } elseif ($code === $dictSize) {
                $entry = $w . substr($w, 0, 2);
            } else {
                return null;
            }

            $resultBytes += strlen($entry);
            if ($resultBytes > $maxOutputBytes) {
                return null;
            }
            $result[] = $entry;

            $dictionary[$dictSize++] = $w . substr($entry, 0, 2);
            $enlargeIn--;
            $w = $entry;

            if ($enlargeIn === 0) {
                $enlargeIn = 1 << $numBits;
                $numBits++;
            }
        }
    }
}
