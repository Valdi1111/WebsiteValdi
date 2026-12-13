<?php

namespace App\Tests\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Model\Epub\EpubSearchPattern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The pattern and the replacement of a find and replace (README §6.11), on plain strings:
 * - normal mode finds the text as typed, regex characters and delimiters included; regex mode is PCRE as typed;
 * - case, "dot matches newline", minimal match, whole words, ^ and $ at each line;
 * - the replacement: literal in normal mode, groups and escapes in regex mode;
 * - a pattern that does not compile is an EditorException with PCRE's message, without a PHP warning; a run that
 *   PCRE stops is an EditorException too.
 */
class EpubSearchPatternTest extends TestCase
{
    /**
     * The text with every match replaced, as a Replace all makes it.
     */
    private static function replaceAll(EpubSearchPattern $pattern, string $text): string
    {
        return $pattern->replaceEach($text, $pattern->replacementFor(...));
    }

    /**
     * @return list<string> the matched texts
     */
    private static function matched(EpubSearchPattern $pattern, string $text): array
    {
        $matches = [];
        $pattern->replaceEach($text, function (array $groups) use (&$matches): string {
            $matches[] = (string) $groups[0][0];

            return '';
        });

        return $matches;
    }

    public function testNormalModeFindsTheTextAsTyped(): void
    {
        $pattern = EpubSearchPattern::compile('a.b/c#(d)~', '$1 \\1', regex: false);

        $this->assertSame(['a.b/c#(d)~'], self::matched($pattern, 'axb/c#(d)~ a.b/c#(d)~'));
        $this->assertSame('axb/c#(d)~ $1 \\1', self::replaceAll($pattern, 'axb/c#(d)~ a.b/c#(d)~'), 'the replacement is literal');
    }

    public function testCaseIsIgnoredUnlessAsked(): void
    {
        $this->assertSame(['Été', 'été', 'ÉTÉ'], self::matched(EpubSearchPattern::compile('été', '', false), 'Été été ÉTÉ'));
        $this->assertSame(['été'], self::matched(EpubSearchPattern::compile('été', '', false, caseSensitive: true), 'Été été ÉTÉ'));
    }

    public function testRegexGroupsInTheReplacement(): void
    {
        $pattern = EpubSearchPattern::compile('<(?<tag>[a-z]+) class="(\w+)">', '[\\2|$2|${2}|${tag}|$0|\\0|$3|\\\\|\\$|\\n|\\t|\\q|$]', regex: true);

        $this->assertSame(
            "[x|x|x|p|<p class=\"x\">|<p class=\"x\">||\\|\$|\n|\t|\\q|\$]",
            self::replaceAll($pattern, '<p class="x">'),
        );
    }

    public function testAGroupThatDidNotMatchIsEmpty(): void
    {
        $pattern = EpubSearchPattern::compile('(a)|(b)', '[$1$2]', regex: true);

        $this->assertSame('[a][b]', self::replaceAll($pattern, 'ab'));
    }

    public function testLinesDotAllAndMinimalMatch(): void
    {
        $this->assertSame(['one', 'two'], self::matched(EpubSearchPattern::compile('^\w+$', '', true), "one\ntwo"), '^ and $ at each line');
        $this->assertSame([], self::matched(EpubSearchPattern::compile('a.b', '', true), "a\nb"));
        $this->assertSame(["a\nb"], self::matched(EpubSearchPattern::compile('a.b', '', true, dotAll: true), "a\nb"));
        $this->assertSame(['<b>x</b> <b>y</b>'], self::matched(EpubSearchPattern::compile('<b>.*</b>', '', true), '<b>x</b> <b>y</b>'));
        $this->assertSame(['<b>x</b>', '<b>y</b>'], self::matched(EpubSearchPattern::compile('<b>.*</b>', '', true, minimal: true), '<b>x</b> <b>y</b>'));
        $this->assertSame(['a.b'], self::matched(EpubSearchPattern::compile('a.b', '', false, dotAll: true, minimal: true), "a\nb a.b"), 'regex options only in regex mode');
    }

    public function testWholeWords(): void
    {
        $this->assertSame(['cat', 'Cat'], self::matched(EpubSearchPattern::compile('cat', '', false, wholeWords: true), 'cat concat cats Cat'));
        $this->assertSame(['così'], self::matched(EpubSearchPattern::compile('così', '', false, wholeWords: true), 'così cosìe'), 'letters of every alphabet are word characters');
        // The "<" of "<p" may touch a word, its "p" may not
        $this->assertSame(['<p', '<p'], self::matched(EpubSearchPattern::compile('<p', '', false, wholeWords: true), 'a<p> <p class <pre>'));
        $this->assertSame(['ab', 'cd'], self::matched(EpubSearchPattern::compile('ab|cd', '', true, wholeWords: true), 'ab cd abc xcd'), 'an alternation stays inside the word edges');
    }

    public function testWholeWordsKeepEveryValidExpression(): void
    {
        // A \Q left open and a start-of-pattern option would take in or displace the wrap
        $this->assertSame(['a.b'], self::matched(EpubSearchPattern::compile('\Qa.b', '', true, wholeWords: true), 'a.b xa.b axb'));
        $this->assertSame(['lorem'], self::matched(EpubSearchPattern::compile('(*ANYCRLF)lorem', '', true, wholeWords: true), 'lorem loremipsum'));
        $this->assertSame(['ab', 'ab'], self::matched(EpubSearchPattern::compile('(?x) a b # the word', '', true), 'ab abc'), 'without Whole words, extended mode as typed');
    }

    public function testAnExpressionWholeWordsCannotWrapIsRefusedWithoutAnOffset(): void
    {
        // Extended mode's comment takes in the closing parenthesis: the offset would be one of the wrapped pattern
        $this->expectException(EditorException::class);
        $this->expectExceptionMessageMatches('/^The regular expression cannot be used with Whole words: missing closing parenthesis\.$/');
        EpubSearchPattern::compile('(?x) a b # the word', '', true, wholeWords: true);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidPatterns(): iterable
    {
        yield 'missing parenthesis' => ['(a', 'missing closing parenthesis at offset 2'];
        // PCRE2 10.42 says "at offset 0" here, newer versions "at offset 1"
        yield 'nothing to repeat' => ['*a', 'quantifier does not follow a repeatable item at offset '];
        yield 'lone backslash' => ['a\\', 'lone backslash'];
        yield 'unknown group name' => ['\\k<x>', 'reference to non-existent subpattern'];
    }

    #[DataProvider('invalidPatterns')]
    public function testAPatternThatDoesNotCompileIsAnEditorException(string $find, string $message): void
    {
        try {
            EpubSearchPattern::compile($find, '', regex: true);
            $this->fail('The pattern compiled.');
        } catch (EditorException $e) {
            $this->assertStringStartsWith('The regular expression is not valid: ', $e->getMessage());
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertStringNotContainsString('preg_match', $e->getMessage());
        }
    }

    public function testTheSameCharactersAreFineInNormalMode(): void
    {
        $this->assertSame(['(a'], self::matched(EpubSearchPattern::compile('(a', '', false), 'x(a'));
        $this->assertSame(['a\\'], self::matched(EpubSearchPattern::compile('a\\', '', false), 'a\\b'));
    }

    public function testAnEmptyFindIsRefused(): void
    {
        $this->expectException(EditorException::class);
        EpubSearchPattern::compile('', 'x', false);
    }

    public function testTheDelimiterCannotBeTyped(): void
    {
        $this->expectException(EditorException::class);
        EpubSearchPattern::compile("a\u{0001}", 'x', true);
    }

    public function testARunThatPcreStopsIsAnEditorException(): void
    {
        $pattern = EpubSearchPattern::compile('(x+x+)+y', 'z', regex: true);

        $this->expectException(EditorException::class);
        $this->expectExceptionMessage('Backtrack limit exhausted');
        self::replaceAll($pattern, str_repeat('x', 40) . '!y');
    }

    public function testARunThatStopsOnTheJitStackIsMadeAgainWithoutJit(): void
    {
        // As Sigil users write it, on a paragraph of 20 KB (a book in one line): JIT's stack ends long before that
        $pattern = EpubSearchPattern::compile('<p>((?!</p>).)*</p>', '[$1]', regex: true);
        $text = 'x <p>' . str_repeat('a', 20000) . 'z</p> y';

        $this->assertSame('x [z] y', self::replaceAll($pattern, $text));
        $this->assertCount(1, self::matched($pattern, $text), 'the matches before the failure are not given twice');
    }

    public function testEmptyMatchesAreMatchesToo(): void
    {
        $this->assertSame("> a\n> b", self::replaceAll(EpubSearchPattern::compile('^', '> ', true), "a\nb"));
    }
}
