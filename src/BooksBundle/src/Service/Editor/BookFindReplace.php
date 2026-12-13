<?php

namespace App\BooksBundle\Service\Editor;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Exception\EditorConflictException;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Model\Api\EditorReplaceFileInput;
use App\BooksBundle\Model\Api\EditorSearchInput;
use App\BooksBundle\Model\EditorSearchScope;
use App\BooksBundle\Model\Epub\EpubArchive;
use App\BooksBundle\Model\Epub\EpubEncryption;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubSearchPattern;
use App\BooksBundle\Model\Epub\EpubText;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;

/**
 * Find and replace over the files of a book open in the editor, like Sigil's (README §6.11):
 * - search() is the dry run: every match of the scope with its file, line and column, a little text around it, and
 *   what it would become; each file with matches comes with its ETag (the sha1 of the bytes searched);
 * - replace() finds the matches again and replaces them, except those the user unticked, through
 *   BookEditor::change(). Every file listed must still have the ETag of the search, else nothing is written (409):
 *   the user searches again. A file that cannot be replaced (PCRE stops, no longer UTF-8...) writes nothing either.
 *
 * The pattern sees the text as the editor shows it (EpubText: "\n" line breaks, no byte order mark), and a replaced
 * file keeps its byte order mark and line breaks. Files that are not UTF-8 or larger than 8 MB are skipped, as the
 * editor shows them read-only. Matches are numbered in each file from 0: a Replace names the unticked ones that way,
 * and the numbers stay right because the file and the pattern are the same as at the search.
 */
class BookFindReplace
{
    /** Matches answered by a search: the others are counted (and replaced), not listed */
    public const int MAX_ROWS = 1000;

    /** Characters of text shown before and after a match, on its line */
    public const int CONTEXT_CHARS = 40;

    /** Characters of a matched text or a replacement shown in a row, the rest cut ("…") */
    public const int MAX_SHOWN_CHARS = 200;

    public function __construct(
        private readonly BookEditor      $editor,
        private readonly EpubTreeBuilder $treeBuilder,
    ) {
    }

    /**
     * The dry run: {matches, total, capped, files, searched, skipped}
     * - matches: the first MAX_ROWS matches, in the order of the files then of the text, each {path, index, line,
     *   column, before, match, after, replacement} (line and column from 1, the column in UTF-16 code units of the
     *   line as the editor counts them);
     * - total: every match of the scope; capped: true when matches does not list them all;
     * - files: each file with matches {path, etag, count}, also those past the cap (what a Replace sends back);
     * - searched: how many files were searched;
     * - skipped: the files of the scope left out {path, reason, message}: not_utf8, too_large, unreadable, missing,
     *   or error (PCRE stopped on that file).
     *
     * @throws EditorException         when the pattern does not compile, or the current file is not a text file
     * @throws EditorNotFoundException when the book has no session, or the current file is not in the book
     */
    public function search(Book $book, EditorSearchInput $search): array
    {
        $pattern = self::pattern($search);

        return $this->editor->inspect($book, function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($search, $pattern): array {
            $rows = [];
            $total = 0;
            $files = [];
            $searched = 0;
            $skipped = [];
            foreach ($this->scope($copy, $package, $search) as $name) {
                try {
                    $bytes = $copy->read($name);
                } catch (EpubReadException $e) {
                    // read() refuses a file over its size limit, and one the file system does not give
                    $tooLarge = str_contains($e->getMessage(), 'is too large');
                    $skipped[] = ['path' => $name, 'reason' => $tooLarge ? 'too_large' : 'unreadable', 'message' => $e->getMessage()];
                    continue;
                }
                if ($bytes === null) {
                    $skipped[] = ['path' => $name, 'reason' => 'missing', 'message' => 'The file is missing from the working copy.'];
                    continue;
                }
                $text = EpubText::decode($bytes);
                if ($text === null) {
                    $skipped[] = ['path' => $name, 'reason' => 'not_utf8', 'message' => 'The file is not UTF-8: it is not searched (the editor shows it read-only).'];
                    continue;
                }
                $rowsBefore = count($rows);
                try {
                    $count = $this->run($pattern, $name, $text->text, [], $rows)['count'];
                } catch (EditorException $e) {
                    // The rows found before PCRE stopped are dropped with the file
                    array_splice($rows, $rowsBefore);
                    $skipped[] = ['path' => $name, 'reason' => 'error', 'message' => $e->getMessage()];
                    continue;
                }
                ++$searched;
                if ($count > 0) {
                    $files[] = ['path' => $name, 'etag' => sha1($bytes), 'count' => $count];
                    $total += $count;
                }
            }

            return [
                'matches' => $rows,
                'total' => $total,
                'capped' => $total > count($rows),
                'files' => $files,
                'searched' => $searched,
                'skipped' => $skipped,
            ];
        });
    }

    /**
     * Replaces the matches of the search in the files listed, except those unticked (skip), all or nothing:
     * 1. every file is read, compared with its ETag, and its new text made: a file that changed or left the book
     *    since the search is a conflict (409 etag_mismatch, naming them all), one that cannot be replaced (not a
     *    text file, not UTF-8, PCRE stops, too large once replaced) an EditorException; either way nothing is written;
     * 2. then the files whose text changed are written, with their byte order mark and line breaks.
     *
     * Answers what BookEditor::change() answers: {result: {replaced, files: [{path, replaced}]}, changed, state}.
     *
     * @param list<EditorReplaceFileInput> $files
     *
     * @throws EditorConflictException when a file changed since the search
     * @throws EditorException         when the pattern does not compile, or a file cannot be replaced
     * @throws EditorNotFoundException when the book has no session
     */
    public function replace(Book $book, EditorSearchInput $search, array $files): array
    {
        $pattern = self::pattern($search);

        return $this->editor->change($book, 'replace', function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($pattern, $files): array {
            $planned = [];
            $conflicts = [];
            foreach ($files as $file) {
                $name = $copy->resolve($file->path);
                if ($name === null) {
                    $conflicts[] = $file->path;
                    continue;
                }
                if (array_key_exists($name, $planned) || in_array($name, $conflicts, true)) {
                    throw new EditorException(sprintf('"%s" is listed twice.', $name));
                }
                if (!EpubTreeBuilder::isTextEntry($name, $package)) {
                    throw new EditorException(sprintf('"%s" is not a text file.', $name));
                }
                $bytes = $copy->read($name);
                if ($bytes === null || sha1($bytes) !== $file->etag) {
                    $conflicts[] = $name;
                    continue;
                }
                // Nothing is replaced once a conflict is known: the rest is only checked for more conflicts
                $planned[$name] = $conflicts === [] ? $this->replaced($pattern, $name, $bytes, $file->skip) : null;
            }
            if ($conflicts !== []) {
                throw new EditorConflictException(EditorConflictException::REASON_ETAG, sprintf(
                    'Changed since the search: %s. Nothing was replaced: search again.',
                    implode(', ', array_map(static fn (string $name): string => '"' . $name . '"', $conflicts)),
                ));
            }

            $report = [];
            $replaced = 0;
            foreach ($planned as $name => $plan) {
                if ($plan['bytes'] !== null) {
                    $copy->write($name, $plan['bytes']);
                }
                $report[] = ['path' => $name, 'replaced' => $plan['replaced']];
                $replaced += $plan['replaced'];
            }

            return ['replaced' => $replaced, 'files' => $report];
        });
    }

    /**
     * The new bytes of a file (null when its text does not change) and how many matches were replaced.
     *
     * @param list<int> $skip
     *
     * @return array{bytes: ?string, replaced: int}
     *
     * @throws EditorException when the file cannot be replaced
     */
    private function replaced(EpubSearchPattern $pattern, string $name, string $bytes, array $skip): array
    {
        $text = EpubText::decode($bytes) ?? throw new EditorException(sprintf('"%s" is not UTF-8: nothing was replaced.', $name));
        try {
            $run = $this->run($pattern, $name, $text->text, array_flip($skip));
        } catch (EditorException $e) {
            throw new EditorException(sprintf('"%s": %s Nothing was replaced.', $name, $e->getMessage()), 0, $e);
        }
        if ($run['text'] === $text->text) {
            // Not even written: the file keeps its bytes (encode() would turn old Mac line breaks into "\n")
            return ['bytes' => null, 'replaced' => $run['replaced']];
        }
        $newBytes = $text->encode($run['text']);
        // A replacement cannot make the text invalid, but a pattern can cut a character in two (\C): never written
        if (!mb_check_encoding($newBytes, 'UTF-8')) {
            throw new EditorException(sprintf('"%s" would no longer be UTF-8 once replaced: nothing was replaced.', $name));
        }
        if (strlen($newBytes) > EpubArchive::MAX_TEXT_BYTES) {
            throw new EditorException(sprintf('"%s" would be larger than %d MB once replaced: nothing was replaced.', $name, EpubArchive::MAX_TEXT_BYTES / 1024 / 1024));
        }

        return ['bytes' => $newBytes, 'replaced' => $run['replaced']];
    }

    /**
     * Runs the pattern over the text of a file and counts the matches:
     * - for a search ($rows given), adds a row for each match while there is room, and changes nothing;
     * - for a replace, makes the new text, the matches in $skip kept as they are.
     *
     * @param array<int, mixed> $skip  match numbers to leave as they are, as keys
     * @param ?list<array>      $rows
     *
     * @return array{text: string, count: int, replaced: int}
     *
     * @throws EditorException when PCRE stops on this text
     */
    private function run(EpubSearchPattern $pattern, string $name, string $text, array $skip, ?array &$rows = null): array
    {
        $count = 0;
        $replaced = 0;
        // Where the previous match was: lines and columns are counted from there, never from the start again
        $cursor = 0;
        $line = 1;
        $lineStart = 0;
        $column = 1;
        $newText = $pattern->replaceEach($text, function (array $groups) use ($pattern, $name, $text, $skip, &$rows, &$count, &$replaced, &$cursor, &$line, &$lineStart, &$column): string {
            $index = $count++;
            [$matched, $offset] = $groups[0];
            $matched = (string) $matched;
            if ($rows === null) {
                if (isset($skip[$index])) {
                    return $matched;
                }
                ++$replaced;

                return $pattern->replacementFor($groups);
            }
            // A search changes nothing: past the cap it only counts
            if (count($rows) < self::MAX_ROWS) {
                $segment = substr($text, $cursor, $offset - $cursor);
                $breaks = substr_count($segment, "\n");
                if ($breaks > 0) {
                    $line += $breaks;
                    $lineStart = $cursor + (int) strrpos($segment, "\n") + 1;
                    $column = 1 + self::utf16Length(substr($text, $lineStart, $offset - $lineStart));
                } else {
                    $column += self::utf16Length($segment);
                }
                $cursor = $offset;
                $end = $offset + strlen($matched);
                $rows[] = [
                    'path' => $name,
                    'index' => $index,
                    'line' => $line,
                    'column' => $column,
                    'before' => self::tail($text, $lineStart, $offset),
                    'match' => self::shorten($matched),
                    'after' => self::head($text, $end),
                    'replacement' => self::shorten($pattern->replacementFor($groups)),
                ];
            }

            return $matched;
        });

        return ['text' => $newText, 'count' => $count, 'replaced' => $replaced];
    }

    /**
     * The text files of the scope, in the order of the Book Browser: the Text files in spine order, then the others.
     *
     * @return list<string>
     *
     * @throws EditorNotFoundException when the current file is not in the book
     * @throws EditorException         when the current file is not a text file
     */
    private function scope(EpubWorkingCopy $copy, ?EpubPackage $package, EditorSearchInput $search): array
    {
        if ($search->scope === EditorSearchScope::Current) {
            $name = $copy->resolve((string) $search->path) ?? throw new EditorNotFoundException(sprintf('The book has no file "%s".', $search->path));
            if (!EpubTreeBuilder::isTextEntry($name, $package)) {
                throw new EditorException(sprintf('"%s" is not a text file.', $name));
            }

            return [$name];
        }

        $names = [];
        foreach ($this->treeBuilder->build($copy, $package, EpubEncryption::none(), []) as $file) {
            $inScope = $file['text'] && match ($search->scope) {
                EditorSearchScope::Html => $file['group'] === EpubTreeBuilder::GROUP_TEXT,
                EditorSearchScope::Css => $file['group'] === EpubTreeBuilder::GROUP_STYLES,
                // By extension when the package does not parse (the media type of the tree comes from it then)
                EditorSearchScope::Opf => $file['media_type'] === 'application/oebps-package+xml',
                EditorSearchScope::Ncx => $file['media_type'] === 'application/x-dtbncx+xml',
                default => true,
            };
            if ($inScope) {
                $names[] = $file['path'];
            }
        }

        return $names;
    }

    private static function pattern(EditorSearchInput $search): EpubSearchPattern
    {
        return EpubSearchPattern::compile(
            $search->find,
            $search->replace,
            $search->regex,
            $search->caseSensitive,
            $search->dotAll,
            $search->minimal,
            $search->wholeWords,
        );
    }

    /**
     * Length of a UTF-8 text in UTF-16 code units, as JavaScript and CodeMirror count: a character outside the Basic
     * Multilingual Plane (an emoji) counts 2.
     */
    private static function utf16Length(string $text): int
    {
        return mb_strlen($text, 'UTF-8') + (int) preg_match_all('/[\xF0-\xF7]/', $text);
    }

    /**
     * The last CONTEXT_CHARS characters of $text between two byte offsets.
     */
    private static function tail(string $text, int $from, int $to): string
    {
        $start = max($from, $to - self::CONTEXT_CHARS * 4);

        return mb_substr(self::whole(substr($text, $start, $to - $start)), -self::CONTEXT_CHARS, null, 'UTF-8');
    }

    /**
     * The first CONTEXT_CHARS characters of $text from a byte offset, up to the end of the line. The line break is
     * looked for in those bytes only: a minified XHTML file may be a single line of megabytes.
     */
    private static function head(string $text, int $from): string
    {
        $bytes = substr($text, $from, self::CONTEXT_CHARS * 4);
        $lineEnd = strpos($bytes, "\n");
        if ($lineEnd !== false) {
            $bytes = substr($bytes, 0, $lineEnd);
        }

        return mb_substr(self::whole($bytes), 0, self::CONTEXT_CHARS, 'UTF-8');
    }

    /**
     * A text cut to MAX_SHOWN_CHARS characters ("…" after a cut).
     */
    private static function shorten(string $text): string
    {
        $text = self::whole($text);

        return mb_strlen($text, 'UTF-8') > self::MAX_SHOWN_CHARS ? mb_substr($text, 0, self::MAX_SHOWN_CHARS, 'UTF-8') . '…' : $text;
    }

    /**
     * Bytes cut at byte offsets without the pieces of characters at their ends, and valid UTF-8 whatever the pattern
     * matched: the answer is JSON, which refuses anything else.
     */
    private static function whole(string $bytes): string
    {
        $bytes = preg_replace('/^[\x80-\xBF]+/', '', $bytes) ?? '';
        $bytes = preg_replace('/(?:[\xC0-\xDF]|[\xE0-\xEF][\x80-\xBF]?|[\xF0-\xF7][\x80-\xBF]{0,2})\z/', '', $bytes) ?? '';

        return mb_scrub($bytes, 'UTF-8');
    }
}
