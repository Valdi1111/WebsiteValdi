<?php

namespace App\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EditorException;

/**
 * A find and replace of the EPUB editor made into a PCRE pattern and a replacement (README §6.11). PCRE2 is Sigil's
 * engine too, so an expression written for Sigil means the same here:
 * - normal mode finds the text as typed; regex mode takes the PCRE expression as it is (no delimiters, nothing to
 *   escape for them);
 * - always "u" (UTF-8; \w, \b and case folding for every alphabet) and "m" (^ and $ at each line, as in the
 *   editor's own Ctrl+F: a book is searched line by line far more often than as a whole); "i" unless case sensitive
 *   (the page ticks it when it switches to regex mode, as Sigil's Regex mode is case sensitive); in regex mode "s"
 *   for "dot matches newline" and "U" for Sigil's "minimal match";
 * - whole words: a match may not start or end inside a word. An edge of the match that is not a word character
 *   (the "<" of "<p") may touch anything, as with CodeMirror's "by word";
 * - the replacement is literal in normal mode. In regex mode $1, \1, ${1} and ${name} are the groups ($0 and \0 the
 *   whole match; two digits at most, as in preg_replace; a group that did not match is empty), \n and \t a line
 *   break and a tab, \\ and \$ a backslash and a dollar; any other backslash stays as it is.
 *
 * The pattern is compiled when it is made: one that does not compile is an EditorException with PCRE's message,
 * never a PHP warning (which Symfony would turn into a 500). A run that stops on PCRE's JIT stack (a long paragraph
 * with "<p>((?!</p>).)*</p>", as Sigil users write) is made again without JIT, which has no such limit; a run that
 * PCRE stops otherwise (backtrack or recursion limit) is an EditorException: the caller leaves that file as it is.
 */
final class EpubSearchPattern
{
    /** A delimiter nobody types: "/", "#" or "~" in the pattern need no escaping */
    private const string DELIMITER = "\x01";

    /** Not inside a word: the character before the position, or the one after it, is not a word character */
    private const string WORD_EDGE = '(?:(?<!\w)|(?!\w))';

    /** PCRE's start-of-pattern options ((*UCP), (*ANYCRLF), (*LIMIT_MATCH=n)...): they must stay at the very start */
    private const string START_OPTIONS = '/^(?:\(\*[A-Z_]+(?:=\d+)?\))+/';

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
            $body = self::wrapInWordEdges($body, $regex);
        }
        $flags = 'mu' . ($caseSensitive ? '' : 'i') . ($regex && $dotAll ? 's' : '') . ($regex && $minimal ? 'U' : '');
        $pattern = self::DELIMITER . $body . self::DELIMITER . $flags;
        // The pattern that runs is compiled here, so a run finds it in PCRE's cache and never warns
        try {
            self::check($pattern);
        } catch (EditorException $e) {
            if (!$wholeWords) {
                throw $e;
            }
            // The expression alone compiled: the offset PCRE gives is one of the wrapped pattern, not of the expression
            throw new EditorException(sprintf('The regular expression cannot be used with Whole words: %s.', preg_replace('/^The regular expression is not valid: |(?: at offset \d+)?\.$/', '', $e->getMessage())));
        }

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
        $flags = PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL;
        $result = preg_replace_callback($this->runnablePattern($text), $each, $text, -1, $count, $flags);
        if ($result === null) {
            throw new EditorException(sprintf('The pattern could not be run on this file: %s.', preg_last_error_msg()));
        }

        return $result;
    }

    /**
     * The pattern, or the pattern without JIT when the text exhausts JIT's stack (PCRE has none of its own without
     * JIT: only its recursion and backtrack limits stop it). Found by a first scan that keeps no match, so that the
     * replacement still streams (a pattern like "." on 8 MB has millions of matches) and $each runs once per match.
     */
    private function runnablePattern(string $text): string
    {
        if (preg_match_all($this->pattern, $text) === false && preg_last_error() === PREG_JIT_STACKLIMIT_ERROR) {
            return self::DELIMITER . '(*NO_JIT)' . substr($this->pattern, strlen(self::DELIMITER));
        }

        return $this->pattern;
    }

    /**
     * The expression between two word edges. Its start-of-pattern options stay first, and in regex mode "\E" ends a
     * "\Q" the expression leaves open, so it does not take in the closing parenthesis. A "#" comment of extended mode
     * ("(?x)") still at the end would: that expression is refused with Whole words (compile()).
     */
    private static function wrapInWordEdges(string $body, bool $regex): string
    {
        $options = '';
        $end = '';
        if ($regex) {
            if (preg_match(self::START_OPTIONS, $body, $match)) {
                $options = $match[0];
                $body = substr($body, strlen($options));
            }
            $end = '\E';
        }

        return $options . self::WORD_EDGE . '(?:' . $body . $end . ')' . self::WORD_EDGE;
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
