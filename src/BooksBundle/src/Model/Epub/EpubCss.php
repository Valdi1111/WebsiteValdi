<?php

namespace App\BooksBundle\Model\Epub;

/**
 * A style sheet read for the reports of the editor (README §6.16): its rules, the selectors of each, and the classes
 * each selector mentions, at their byte offsets in the file, so that the reports can say where a class is and a rule
 * can be removed with every other byte left as it was.
 *
 * It is read as CSS reads it (CSS Syntax), as far as the reports need:
 * - comments, strings and escapes are read: a "{" or a "," in a string (content: "{") is not markup, and ".a\:b" is
 *   the class "a:b", ".\31 0" the class "10";
 * - the blocks of @media, @supports, @document, @container and @layer hold rules, read as the top level is; the other
 *   at-rules (@font-face, @page, @keyframes, @counter-style...) have no selectors and their block is skipped whole;
 *   @import, @charset and @namespace end at their ";";
 * - a selector list is split at its commas outside parentheses, brackets and strings. A class inside a functional
 *   pseudo-class (:not(), :is(), :where(), :has(), :nth-child(2n of .a)...) is mentioned but not required: the
 *   selector may match an element without it. [class~=x] and [class=x] mention x, never require it;
 * - an unquoted url() is one token, whatever it holds ("url(data:image/svg+xml;utf8,<svg>{…}</svg>)");
 * - "<!--" and "-->" at the top level are skipped, as CSS skips them (old books wrap their style sheets in them), and
 *   so is a byte order mark at the start.
 *
 * What CSS itself reads as an error is read as CSS reads it, as far as it goes, and is a problem: a comment, a string,
 * a block or a parenthesis not closed at the end, a string cut by a line break, a "}" that closes no block. The
 * reports still list the classes of such a style sheet; the cleanup leaves it as it is.
 */
final class EpubCss
{
    /** The at-rules whose block holds rules (lower case, without "@") */
    private const array NESTING = ['media', 'supports', 'document', '-moz-document', 'container', 'layer'];

    private const string BOM = "\u{FEFF}";

    /** The bytes of the characters of a name (CSS "ident code points"): ASCII letters, digits, "-", "_", and every byte of a character beyond ASCII */
    private const string NAME_BYTES = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-_'
        . "\x80\x81\x82\x83\x84\x85\x86\x87\x88\x89\x8A\x8B\x8C\x8D\x8E\x8F\x90\x91\x92\x93\x94\x95\x96\x97\x98\x99\x9A\x9B\x9C\x9D\x9E\x9F"
        . "\xA0\xA1\xA2\xA3\xA4\xA5\xA6\xA7\xA8\xA9\xAA\xAB\xAC\xAD\xAE\xAF\xB0\xB1\xB2\xB3\xB4\xB5\xB6\xB7\xB8\xB9\xBA\xBB\xBC\xBD\xBE\xBF"
        . "\xC0\xC1\xC2\xC3\xC4\xC5\xC6\xC7\xC8\xC9\xCA\xCB\xCC\xCD\xCE\xCF\xD0\xD1\xD2\xD3\xD4\xD5\xD6\xD7\xD8\xD9\xDA\xDB\xDC\xDD\xDE\xDF"
        . "\xE0\xE1\xE2\xE3\xE4\xE5\xE6\xE7\xE8\xE9\xEA\xEB\xEC\xED\xEE\xEF\xF0\xF1\xF2\xF3\xF4\xF5\xF6\xF7\xF8\xF9\xFA\xFB\xFC\xFD\xFE\xFF";

    /** @var list<array{offset: int, message: string}> */
    private array $problems = [];

    /**
     * @param list<array<string, mixed>> $items the rules and at-rules of the top level, see read()
     */
    private function __construct(public readonly string $css, private array $items = [])
    {
    }

    /**
     * Reads a style sheet (or the content of a <style> element). Its items, in the order of the file:
     * - a rule: {type: "rule", start, end, selectors: [{text, classes: [{name, offset, required}]}]}, start at its
     *   first selector, end after its "}";
     * - an at-rule whose block holds rules: {type: "block", name, prelude, start, end, items}, start at its "@";
     * - anything else (another at-rule, text that is no rule): {type: "other", start, end}.
     *
     * Offsets are byte offsets in $css. Nothing is ever refused: see getProblems().
     */
    public static function read(string $css): self
    {
        $sheet = new self($css);
        $position = str_starts_with($css, self::BOM) ? strlen(self::BOM) : 0;
        $sheet->items = $sheet->items($position, false);

        return $sheet;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getItems(): array
    {
        return $this->items;
    }

    /**
     * What CSS reads as an error, by byte offset: such a style sheet is read as far as it goes, and never cleaned.
     *
     * @return list<array{offset: int, message: string}>
     */
    public function getProblems(): array
    {
        return $this->problems;
    }

    /**
     * Every class mentioned in a selector, in the order of the file, with the offset of its "." (of the "[" of an
     * attribute selector) and whether the selector requires it.
     *
     * @return list<array{name: string, offset: int, required: bool}>
     */
    public function getClasses(): array
    {
        $classes = [];
        foreach (self::rulesOf($this->items) as $rule) {
            foreach ($rule['selectors'] as $selector) {
                array_push($classes, ...$selector['classes']);
            }
        }

        return $classes;
    }

    /**
     * The rules of a list of items and of the blocks in it, in the order of the file.
     *
     * @param list<array<string, mixed>> $items
     *
     * @return \Generator<array<string, mixed>>
     */
    private static function rulesOf(array $items): \Generator
    {
        foreach ($items as $item) {
            if ($item['type'] === 'rule') {
                yield $item;
            } elseif ($item['type'] === 'block') {
                yield from self::rulesOf($item['items']);
            }
        }
    }

    /**
     * The rules and at-rules from $position, up to the end (the top level) or to the "}" that closes the block they
     * are in ($nested; $position is then after it).
     *
     * @return list<array<string, mixed>>
     */
    private function items(int &$position, bool $nested): array
    {
        $css = $this->css;
        $length = strlen($css);
        $items = [];
        while (true) {
            $position = $this->skipSpace($position, !$nested);
            if ($position >= $length) {
                if ($nested) {
                    $this->problem($length, 'A block is not closed at the end of the style sheet.');
                }

                return $items;
            }
            $start = $position;
            if ($css[$position] === '}') {
                ++$position;
                if ($nested) {
                    return $items;
                }
                $this->problem($start, 'A "}" closes no block.');
                $items[] = ['type' => 'other', 'start' => $start, 'end' => $position];
                continue;
            }
            if ($css[$position] === '@') {
                $name = strtolower(self::ident($css, $position + 1, $length)[0] ?? '');
                [$stop, $position] = $this->prelude($position + 1, true, $nested);
                if ($stop === '{' && in_array($name, self::NESTING, true)) {
                    $prelude = trim(substr($css, $start, $position - $start));
                    ++$position;
                    $children = $this->items($position, true);
                    $items[] = ['type' => 'block', 'name' => $name, 'prelude' => $prelude, 'start' => $start, 'end' => $position, 'items' => $children];
                    continue;
                }
                if ($stop === '{') {
                    $position = $this->skipBlock($position);
                } elseif ($stop === ';') {
                    ++$position;
                }
                // A "}" ending an at-rule cut short closes the block it is in, at the next turn
                $items[] = ['type' => 'other', 'start' => $start, 'end' => $position];
                continue;
            }
            [$stop, $position] = $this->prelude($position, false, $nested);
            if ($stop === '{') {
                $preludeEnd = $position;
                $position = $this->skipBlock($position);
                $items[] = ['type' => 'rule', 'start' => $start, 'end' => $position, 'selectors' => $this->selectors($start, $preludeEnd)];
                continue;
            }
            // Selectors without a block, which CSS drops
            if ($stop === ';') {
                ++$position;
            }
            $items[] = ['type' => 'other', 'start' => $start, 'end' => $position];
        }
    }

    /**
     * After white space and comments; at the top level also after "<!--" and "-->".
     */
    private function skipSpace(int $position, bool $topLevel): int
    {
        $css = $this->css;
        $length = strlen($css);
        while ($position < $length) {
            $position += strspn($css, " \t\n\r\f", $position);
            if (substr_compare($css, '/*', $position, 2) === 0) {
                $position = $this->skipComment($position);
            } elseif ($topLevel && substr_compare($css, '<!--', $position, 4) === 0) {
                $position += 4;
            } elseif ($topLevel && substr_compare($css, '-->', $position, 3) === 0) {
                $position += 3;
            } else {
                break;
            }
        }

        return min($position, $length);
    }

    /**
     * The prelude of a rule or an at-rule: from $position up to its "{" (or its ";" for an at-rule, and inside a block
     * for anything), outside strings, comments, parentheses and brackets; or up to the "}" of the block it is in.
     *
     * @return array{string, int} the character it stopped at ("" at the end) and its offset
     */
    private function prelude(int $position, bool $atRule, bool $nested): array
    {
        $css = $this->css;
        $length = strlen($css);
        $closers = [];
        while (true) {
            $position += strcspn($css, "{}();[]\"'/\\", $position);
            if ($position >= $length) {
                if ($closers !== []) {
                    $this->problem($length, 'A parenthesis or a bracket is not closed at the end of the style sheet.');
                }

                return ['', $length];
            }
            $char = $css[$position];
            if ($char === '{' || $char === '}' || $char === ';') {
                if ($closers === [] && ($char !== ';' || $atRule || $nested)) {
                    return [$char, $position];
                }
                if ($char === '{') {
                    $closers[] = '}';
                } elseif ($char === '}' && end($closers) === '}') {
                    array_pop($closers);
                }
                ++$position;
                continue;
            }
            $position = $this->skipToken($position, $closers);
        }
    }

    /**
     * After the block that starts at $position (its "{"), nested blocks, strings, comments and url() read.
     */
    private function skipBlock(int $position): int
    {
        $css = $this->css;
        $length = strlen($css);
        $closers = ['}'];
        ++$position;
        while (true) {
            $position += strcspn($css, "{}()[]\"'/\\", $position);
            if ($position >= $length) {
                $this->problem($length, 'A block is not closed at the end of the style sheet.');

                return $length;
            }
            $char = $css[$position];
            if ($char === '{') {
                $closers[] = '}';
                ++$position;
            } elseif ($char === '}') {
                ++$position;
                // Inside parentheses or brackets, a "}" closes nothing (CSS reads it so too)
                if (end($closers) === '}') {
                    array_pop($closers);
                    if ($closers === []) {
                        return $position;
                    }
                }
            } else {
                $position = $this->skipToken($position, $closers);
            }
        }
    }

    /**
     * After the token that starts at $position: a string, a comment, an escape, an unquoted url(), or one of ( ) [ ]
     * (pushed on or popped from $closers), or any other byte.
     *
     * @param list<string> $closers
     */
    private function skipToken(int $position, array &$closers): int
    {
        $css = $this->css;
        $char = $css[$position];
        if ($char === '"' || $char === "'") {
            return $this->skipString($position);
        }
        if ($char === '/') {
            return ($css[$position + 1] ?? '') === '*' ? $this->skipComment($position) : $position + 1;
        }
        if ($char === '\\') {
            return self::validEscape($css, $position, strlen($css)) ? $position + 2 : $position + 1;
        }
        if ($char === '(' && self::isUnquotedUrl($css, $position)) {
            return $this->skipUrl($position + 1);
        }
        if ($char === '(' || $char === '[') {
            $closers[] = $char === '(' ? ')' : ']';
        } elseif (($char === ')' || $char === ']') && end($closers) === $char) {
            array_pop($closers);
        }

        return $position + 1;
    }

    /**
     * After the string that starts at $position (its quote). A line break ends it, as in CSS (a "bad string"), and is
     * not part of it.
     */
    private function skipString(int $position): int
    {
        $css = $this->css;
        $length = strlen($css);
        $quote = $css[$position];
        ++$position;
        while (true) {
            $position += strcspn($css, $quote . "\\\n\r\f", min($position, $length));
            if ($position >= $length) {
                $this->problem($length, 'A string is not closed at the end of the style sheet.');

                return $length;
            }
            $char = $css[$position];
            if ($char === $quote) {
                return $position + 1;
            }
            if ($char === '\\') {
                // An escaped line break continues the string
                $position += substr_compare($css, "\r\n", $position + 1, 2) === 0 ? 3 : 2;
                continue;
            }
            $this->problem($position, 'A string is cut by a line break.');

            return $position;
        }
    }

    /**
     * After the comment that starts at $position ("/*").
     */
    private function skipComment(int $position): int
    {
        $end = strpos($this->css, '*/', $position + 2);
        if ($end === false) {
            $this->problem(strlen($this->css), 'A comment is not closed at the end of the style sheet.');

            return strlen($this->css);
        }

        return $end + 2;
    }

    /**
     * After an unquoted url(), from just after its "(" to after its ")", escapes read.
     */
    private function skipUrl(int $position): int
    {
        $css = $this->css;
        $length = strlen($css);
        while (true) {
            $position += strcspn($css, ")\\", min($position, $length));
            if ($position >= $length) {
                $this->problem($length, 'A url() is not closed at the end of the style sheet.');

                return $length;
            }
            if ($css[$position] === ')') {
                return $position + 1;
            }
            $position += 2;
        }
    }

    /**
     * Whether the "(" at $position opens an unquoted url(): "url" before it (not the end of a longer name), and no
     * quote after it.
     */
    private static function isUnquotedUrl(string $css, int $position): bool
    {
        if ($position < 3 || strcasecmp(substr($css, $position - 3, 3), 'url') !== 0) {
            return false;
        }
        if ($position > 3 && strspn($css[$position - 4], self::NAME_BYTES . '\\') === 1) {
            return false;
        }
        $next = $position + 1 + strspn($css, " \t\n\r\f", $position + 1);

        return !in_array($css[$next] ?? '', ['"', "'"], true);
    }

    /**
     * The selectors of a rule's prelude ($start to $end): split at its commas outside parentheses, brackets, strings
     * and comments.
     *
     * @return list<array{text: string, classes: list<array{name: string, offset: int, required: bool}>}>
     */
    private function selectors(int $start, int $end): array
    {
        $css = $this->css;
        $pieces = [];
        $pieceStart = $start;
        $closers = [];
        $position = $start;
        while ($position < $end) {
            $position += strcspn($css, ",()[]\"'/\\", $position, $end - $position);
            if ($position >= $end) {
                break;
            }
            if ($css[$position] === ',' && $closers === []) {
                $pieces[] = [$pieceStart, $position];
                $pieceStart = ++$position;
                continue;
            }
            $position = $css[$position] === ',' ? $position + 1 : $this->skipToken($position, $closers);
        }
        $pieces[] = [$pieceStart, $end];

        $selectors = [];
        foreach ($pieces as [$pieceStart, $pieceEnd]) {
            $selectors[] = [
                'text' => trim(preg_replace('/\s+/', ' ', substr($css, $pieceStart, $pieceEnd - $pieceStart)) ?? ''),
                'classes' => $this->classes($pieceStart, $pieceEnd),
            ];
        }

        return $selectors;
    }

    /**
     * The classes of one selector ($start to $end): each "." followed by a name, required unless it is inside
     * parentheses (a functional pseudo-class); the classes [class~=x] and [class=x] name, never required.
     *
     * @return list<array{name: string, offset: int, required: bool}>
     */
    private function classes(int $start, int $end): array
    {
        $css = $this->css;
        $classes = [];
        $closers = [];
        $position = $start;
        while ($position < $end) {
            $position += strcspn($css, '.[()"\'/\\', $position, $end - $position);
            if ($position >= $end) {
                break;
            }
            $char = $css[$position];
            if ($char === '.') {
                $name = self::ident($css, $position + 1, $end);
                if ($name !== null) {
                    $classes[] = ['name' => $name[0], 'offset' => $position, 'required' => $closers === []];
                    $position = $name[1];
                } else {
                    ++$position;
                }
                continue;
            }
            if ($char === '[') {
                $close = $this->attributeEnd($position, $end);
                foreach (self::attributeClasses(substr($css, $position, $close - $position)) as $name) {
                    $classes[] = ['name' => $name, 'offset' => $position, 'required' => false];
                }
                $position = $close;
                continue;
            }
            $position = $this->skipToken($position, $closers);
        }

        return $classes;
    }

    /**
     * After the attribute selector that starts at $position ("["), strings and escapes read.
     */
    private function attributeEnd(int $position, int $end): int
    {
        $css = $this->css;
        ++$position;
        while ($position < $end) {
            $position += strcspn($css, ']"\'\\', $position, $end - $position);
            if ($position >= $end) {
                break;
            }
            $char = $css[$position];
            if ($char === ']') {
                return $position + 1;
            }
            $position = $char === '\\' ? $position + 2 : $this->skipString($position);
        }

        return $end;
    }

    /**
     * The classes an attribute selector names: the words of [class~=x] and [class="x y"] (any namespace, the
     * attribute name in any letter case), none for the others.
     *
     * @return list<string>
     */
    private static function attributeClasses(string $selector): array
    {
        if (!preg_match('/^\[\s*(?:(?:[\w-]*|\*)\|)?class\s*~?=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|\'((?:[^\'\\\\]|\\\\.)*)\'|((?:[^\s\]\\\\]|\\\\.)+))/is', $selector, $match)) {
            return [];
        }
        $value = ($match[1] ?? '') . ($match[2] ?? '') . ($match[3] ?? '');
        $value = preg_replace_callback('/\\\\(?:([0-9a-f]{1,6})(?:\r\n|[ \t\r\n\f])?|(.))/is', static fn (array $escape): string => ($escape[1] ?? '') !== ''
            ? self::codePoint((int) hexdec($escape[1]))
            : $escape[2], $value) ?? $value;

        return preg_split('/[ \t\n\r\f]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * The name (CSS "ident") that starts at $position, its escapes read, and the offset after it; null when no name
     * starts there.
     *
     * @return array{string, int}|null
     */
    private static function ident(string $css, int $position, int $end): ?array
    {
        if (!self::startsIdent($css, $position, $end)) {
            return null;
        }
        $name = '';
        while ($position < $end) {
            $run = strspn($css, self::NAME_BYTES, $position, $end - $position);
            if ($run > 0) {
                $name .= substr($css, $position, $run);
                $position += $run;
                continue;
            }
            if ($css[$position] === '\\' && self::validEscape($css, $position, $end)) {
                [$character, $position] = self::escape($css, $position + 1, $end);
                $name .= $character;
                continue;
            }
            break;
        }

        return [$name, $position];
    }

    /**
     * Whether a name starts at $position: a letter, "_", a character beyond ASCII or an escape, maybe after a "-";
     * or "--".
     */
    private static function startsIdent(string $css, int $position, int $end): bool
    {
        if ($position >= $end) {
            return false;
        }
        $char = $css[$position];
        if ($char === '-') {
            if ($position + 1 >= $end) {
                return false;
            }
            $next = $css[$position + 1];

            return $next === '-' || self::isNameStart($next) || ($next === '\\' && self::validEscape($css, $position + 1, $end));
        }

        return self::isNameStart($char) || ($char === '\\' && self::validEscape($css, $position, $end));
    }

    private static function isNameStart(string $byte): bool
    {
        return ctype_alpha($byte) || $byte === '_' || ord($byte) >= 0x80;
    }

    /**
     * Whether the "\" at $position starts an escape: it is not followed by a line break or the end.
     */
    private static function validEscape(string $css, int $position, int $end): bool
    {
        return $position + 1 < $end && !in_array($css[$position + 1], ["\n", "\r", "\f"], true);
    }

    /**
     * The character of the escape after a "\" (at $position): up to six hexadecimal digits and one white space after
     * them (U+FFFD for 0, a surrogate or beyond U+10FFFF, as CSS reads them), or the character itself.
     *
     * @return array{string, int} the character and the offset after the escape
     */
    private static function escape(string $css, int $position, int $end): array
    {
        $digits = strspn($css, '0123456789abcdefABCDEF', $position, min(6, $end - $position));
        if ($digits === 0) {
            $byte = ord($css[$position]);
            $length = match (true) {
                $byte >= 0xF0 => 4,
                $byte >= 0xE0 => 3,
                $byte >= 0xC0 => 2,
                default => 1,
            };
            $length = min($length, $end - $position);

            return [substr($css, $position, $length), $position + $length];
        }
        $code = (int) hexdec(substr($css, $position, $digits));
        $position += $digits;
        if ($position + 1 < $end && $css[$position] === "\r" && $css[$position + 1] === "\n") {
            $position += 2;
        } elseif ($position < $end && in_array($css[$position], [' ', "\t", "\n", "\r", "\f"], true)) {
            ++$position;
        }

        return [self::codePoint($code), $position];
    }

    private static function codePoint(int $code): string
    {
        return $code === 0 || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF) ? "\u{FFFD}" : (string) mb_chr($code, 'UTF-8');
    }

    private function problem(int $offset, string $message): void
    {
        $this->problems[] = ['offset' => $offset, 'message' => $message];
    }
}
