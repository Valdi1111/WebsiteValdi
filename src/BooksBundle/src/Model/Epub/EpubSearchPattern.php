<?php

namespace App\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EditorException;

/**
 * A find and replace of the EPUB editor made into a PCRE pattern and a replacement (README §6.11). Sigil uses PCRE
 * too, so an expression written for Sigil works the same here:
 * - normal mode finds the text as typed; regex mode takes the PCRE expression as it is (no delimiters, nothing to
 *   escape for them);
 * - always "u" (UTF-8; \w, \b and case folding for every alphabet) and "m" (^ and $ at each line, as in Sigil and in
 *   the editor's own search); "i" unless case sensitive; in regex mode "s" for "dot matches newline" and "U" for
 *   Sigil's "minimal match";
 * - whole words: a match may not start or end inside a word. An edge of the match that is not a word character
 *   (the "<" of "<p") may touch anything, as with CodeMirror's "by word";
 * - the replacement is literal in normal mode. In regex mode $1, \1, ${1} and ${name} are the groups ($0 and \0 the
 *   whole match; two digits at most, as in preg_replace; a group that did not match is empty), \n and \t a line
 *   break and a tab, \\ and \$ a backslash and a dollar; any other backslash stays as it is.
 *
 * The pattern is compiled when it is made: one that does not compile is an EditorException with PCRE's message,
 * never a PHP warning (which Symfony would turn into a 500). A run that PCRE stops (backtrack limit, JIT stack) is
 * an EditorException too: the caller leaves that file as it is.
 */
final class EpubSearchPattern
{
    /** A delimiter nobody types: "/", "#" or "~" in the pattern need no escaping */
    private const string DELIMITER = "\x01";

    /** Not inside a word: the character before the position, or the one after it, is not a word character */
    private const string WORD_EDGE = '(?:(?<!\w)|(?!\w))';

    /**
     * @param list<array{text: string}|array{group: int|string}> $replacement literal parts and groups, in order
     */
    private function __construct(
        public readonly string $pattern,
        private readonly array $replacement,
    ) {
    }

    /**
     * @throws EditorException when the pattern is empty or does not compile
     */
    public static function compile(
        string $find,
        string $replace,
        bool   $regex,
        bool   $caseSensitive = false,
        bool   $dotAll = false,
        bool   $minimal = false,
        bool   $wholeWords = false,
    ): self {
        if ($find === '') {
            throw new EditorException('Type what to find.');
        }
        if (str_contains($find, self::DELIMITER)) {
            throw new EditorException('What to find cannot contain the control character U+0001.');
        }
        if ($regex) {
            // It would escape the delimiter, and PHP's message would only speak of the delimiter
            if ((strlen($find) - strlen(rtrim($find, '\\'))) % 2 === 1) {
                throw new EditorException('The regular expression is not valid: it ends with a lone backslash (write \\\\ to find a backslash).');
            }
            // Compiled alone first, so the offsets of PCRE's messages are those of the expression as typed
            self::check(self::DELIMITER . $find . self::DELIMITER . 'u');
        }

        $body = $regex ? $find : preg_quote($find, self::DELIMITER);
        if ($wholeWords) {
            $body = self::WORD_EDGE . '(?:' . $body . ')' . self::WORD_EDGE;
        }
        $flags = 'mu' . ($caseSensitive ? '' : 'i') . ($regex && $dotAll ? 's' : '') . ($regex && $minimal ? 'U' : '');
        $pattern = self::DELIMITER . $body . self::DELIMITER . $flags;
        // The pattern that runs is compiled here, so a run finds it in PCRE's cache and never warns
        self::check($pattern);

        return new self($pattern, $regex ? self::parseReplacement($replace) : [['text' => $replace]]);
    }

    /**
     * Runs the pattern over a text, match after match in their order: $each gets the groups of a match (see
     * replacementFor()) and returns what the match becomes. Answers the new text.
     *
     * @param callable(array<int|string, array{0: ?string, 1: int}>): string $each
     *
     * @throws EditorException when PCRE stops on this text (backtrack limit, JIT stack...): $each may have run for
     *                         some matches already, and none of it may be used
     */
    public function replaceEach(string $text, callable $each): string
    {
        $result = preg_replace_callback($this->pattern, $each, $text, -1, $count, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        if ($result === null) {
            throw new EditorException(sprintf('The pattern could not be run on this file: %s.', preg_last_error_msg()));
        }

        return $result;
    }

    /**
     * What a match becomes. $groups are those preg_replace_callback() gives with PREG_OFFSET_CAPTURE and
     * PREG_UNMATCHED_AS_NULL: [text, byte offset] by number and by name, [null, -1] for a group that did not match.
     *
     * @param array<int|string, array{0: ?string, 1: int}> $groups
     */
    public function replacementFor(array $groups): string
    {
        $result = '';
        foreach ($this->replacement as $part) {
            $result .= isset($part['group']) ? (string) ($groups[$part['group']][0] ?? '') : $part['text'];
        }

        return $result;
    }

    /**
     * Compiles a pattern, PCRE's warning caught: an EditorException with its message when it does not compile.
     */
    private static function check(string $pattern): void
    {
        $warning = null;
        set_error_handler(static function (int $type, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });
        try {
            $result = preg_match($pattern, '');
        } finally {
            restore_error_handler();
        }
        if ($result === false) {
            $message = preg_replace('/^preg_match\(\): (?:Compilation failed: )?/', '', (string) $warning);
            throw new EditorException(sprintf('The regular expression is not valid: %s.', $message !== null && $message !== '' ? $message : preg_last_error_msg()));
        }
    }

    /**
     * The parts of a regex replacement: literal text, and the groups it names.
     *
     * @return list<array{text: string}|array{group: int|string}>
     */
    private static function parseReplacement(string $replace): array
    {
        preg_match_all('/\\\\(\d{1,2}|.)|\$(\d{1,2})|\$\{(\w+)\}|[^\\\\$]+|[\\\\$]/su', $replace, $tokens, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $parts = [];
        $text = '';
        foreach ($tokens as $token) {
            $group = null;
            if (isset($token[1])) {
                if (ctype_digit($token[1])) {
                    $group = (int) $token[1];
                } else {
                    $text .= match ($token[1]) {
                        'n' => "\n",
                        't' => "\t",
                        '\\', '$' => $token[1],
                        default => '\\' . $token[1],
                    };
                }
            } elseif (isset($token[2])) {
                $group = (int) $token[2];
            } elseif (isset($token[3])) {
                $group = ctype_digit($token[3]) ? (int) $token[3] : $token[3];
            } else {
                $text .= $token[0];
            }
            if ($group !== null) {
                if ($text !== '') {
                    $parts[] = ['text' => $text];
                    $text = '';
                }
                $parts[] = ['group' => $group];
            }
        }
        if ($text !== '') {
            $parts[] = ['text' => $text];
        }

        return $parts;
    }
}
