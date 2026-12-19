<?php

namespace App\Tests\BooksBundle\Model\Epub;

use App\BooksBundle\Model\Epub\EpubCss;
use PHPUnit\Framework\TestCase;

/**
 * The style sheet reader of the reports (README §6.16): the rules and their byte offsets, selector lists split at
 * their top-level commas, the classes each selector mentions and requires (escapes, functional pseudo-classes,
 * attribute selectors), strings, comments and url() that hold markup characters, the blocks of @media and @supports,
 * the opaque at-rules, and what CSS reads as an error.
 */
class EpubCssTest extends TestCase
{
    public function testRulesWithTheirSelectorsAndOffsets(): void
    {
        $css = "p { margin: 0 }\n.a, h1.b > span { color: red }\n";
        $sheet = EpubCss::read($css);

        $items = $sheet->getItems();
        $this->assertCount(2, $items);
        $this->assertSame(['rule', 0, 15], [$items[0]['type'], $items[0]['start'], $items[0]['end']]);
        $this->assertSame(['rule', 16, strlen($css) - 1], [$items[1]['type'], $items[1]['start'], $items[1]['end']]);
        $this->assertSame(['.a', 'h1.b > span'], array_column($items[1]['selectors'], 'text'));
        $this->assertSame([
            ['name' => 'a', 'offset' => 16, 'required' => true],
            ['name' => 'b', 'offset' => 22, 'required' => true],
        ], $sheet->getClasses());
        $this->assertSame([], $sheet->getProblems());
    }

    public function testEscapedClassNames(): void
    {
        $sheet = EpubCss::read(".a\\:b, .\\31 0, .a\\.b, .\\@x, .é-1, .-x, .--y, .x\\31\r\ny, .\\0 { }");

        $this->assertSame(['a:b', '10', 'a.b', '@x', 'é-1', '-x', '--y', 'x1y', "\u{FFFD}"], array_column($sheet->getClasses(), 'name'));
    }

    public function testWhatIsNoClass(): void
    {
        // An escaped dot, a number, a dot in an attribute value, a class in a string or a comment
        $sheet = EpubCss::read("#a\\.b, .5em, a[href\$='.pdf'], p::after /* .c */ { content: '.d' }");

        $this->assertSame([], $sheet->getClasses());
        $this->assertSame(['#a\\.b', '.5em', "a[href\$='.pdf']", 'p::after /* .c */'], array_column($sheet->getItems()[0]['selectors'], 'text'));
    }

    public function testStringsAndCommentsHoldingMarkupCharacters(): void
    {
        $css = ".a[title=\"{,}\"], .b { content: \"}\"; quotes: '{' '\\'}' }\n/* .x { } */ .c /* , .z */ { }";
        $sheet = EpubCss::read($css);

        $items = $sheet->getItems();
        $this->assertCount(2, $items);
        $this->assertSame(['.a[title="{,}"]', '.b'], array_column($items[0]['selectors'], 'text'));
        $this->assertSame(strpos($css, "\n"), $items[0]['end']);
        $this->assertSame(['.c /* , .z */'], array_column($items[1]['selectors'], 'text'));
        $this->assertSame(['a', 'b', 'c'], array_column($sheet->getClasses(), 'name'));
        $this->assertSame([], $sheet->getProblems());
    }

    public function testAnUnquotedUrlIsOneToken(): void
    {
        $sheet = EpubCss::read(".a { background: url(data:image/svg+xml;utf8,<svg><style>p{fill:red}</style></svg>) }\n.b { background: url( \"x}.png\" ) }\n.c {}");

        $this->assertSame(['a', 'b', 'c'], array_column($sheet->getClasses(), 'name'));
        $this->assertSame([], $sheet->getProblems());
    }

    public function testFunctionalPseudoClassesMentionWithoutRequiring(): void
    {
        $sheet = EpubCss::read("p:not(.a):is(.b, .c) .d:has(> .e) li:nth-child(2n of .f)::before, .g:where(.h) { }");

        $selectors = $sheet->getItems()[0]['selectors'];
        $this->assertCount(2, $selectors, 'the commas inside :is() split nothing');
        $this->assertSame([['a', false], ['b', false], ['c', false], ['d', true], ['e', false], ['f', false]], array_map(static fn (array $class): array => [$class['name'], $class['required']], $selectors[0]['classes']));
        $this->assertSame([['g', true], ['h', false]], array_map(static fn (array $class): array => [$class['name'], $class['required']], $selectors[1]['classes']));
    }

    public function testAttributeSelectorsOnClass(): void
    {
        $sheet = EpubCss::read("[class~=x], p[CLASS=\"y z\"], [class^=w], [*|class~='v'], [data-class=u] { }");

        $this->assertSame([['x', false], ['y', false], ['z', false], ['v', false]], array_map(static fn (array $class): array => [$class['name'], $class['required']], $sheet->getClasses()));
    }

    public function testAtRules(): void
    {
        $css = "@charset \"utf-8\";\n@import url(fonts.css) screen;\n@font-face { font-family: F; src: url(f.woff2) }\n"
            . "@page :first { margin: 0; @top-center { content: \".no\" } }\n@keyframes k { from { opacity: 0 } 50.5% { opacity: .5 } }\n"
            . "@media print and (min-width: 10em) {\n  .p { }\n  @supports (display: grid) { .q { } }\n}\n@MEDIA screen { .r {} }\n";
        $sheet = EpubCss::read($css);

        $items = $sheet->getItems();
        $this->assertSame(['other', 'other', 'other', 'other', 'other', 'block', 'block'], array_column($items, 'type'));
        $this->assertSame('media', $items[5]['name']);
        $this->assertSame('@media print and (min-width: 10em)', $items[5]['prelude']);
        $this->assertSame(['rule', 'block'], array_column($items[5]['items'], 'type'));
        $this->assertSame('supports', $items[5]['items'][1]['name']);
        $this->assertSame(strpos($css, "}\n@MEDIA") + 1, $items[5]['end']);
        $this->assertSame(['p', 'q', 'r'], array_column($sheet->getClasses(), 'name'), 'no selector in @font-face, @page, @keyframes');
        $this->assertSame([], $sheet->getProblems());
    }

    public function testTheMarkersOfOldStyleSheetsAndAByteOrderMark(): void
    {
        $css = "\u{FEFF}<!--\n.a { }\n-->";
        $sheet = EpubCss::read($css);

        $this->assertSame([['rule', 8, 14]], array_map(static fn (array $item): array => [$item['type'], $item['start'], $item['end']], $sheet->getItems()));
        $this->assertSame([], $sheet->getProblems());
    }

    public function testWhatCssReadsAsAnErrorIsAProblem(): void
    {
        $this->assertSame([['offset' => 5, 'message' => 'A "}" closes no block.']], EpubCss::read('.a{} } .b {}')->getProblems());
        $this->assertSame(['A comment is not closed at the end of the style sheet.'], array_column(EpubCss::read('.a{} /* .b {}')->getProblems(), 'message'));
        $this->assertSame(['A block is not closed at the end of the style sheet.'], array_column(EpubCss::read('.a { color: red')->getProblems(), 'message'));
        $this->assertSame(['A block is not closed at the end of the style sheet.'], array_column(EpubCss::read('@media print { .a {} ')->getProblems(), 'message'));
        $this->assertSame(['A string is cut by a line break.'], array_column(EpubCss::read(".a { content: \"x\n}")->getProblems(), 'message'));
        $this->assertSame(['A string is not closed at the end of the style sheet.', 'A block is not closed at the end of the style sheet.'], array_column(EpubCss::read('.a { content: "x}')->getProblems(), 'message'));
        // As in CSS, a parenthesis left open takes the rest of the style sheet into the selector
        $sheet = EpubCss::read(".a:not(.b { } .c { }");
        $this->assertSame(['A parenthesis or a bracket is not closed at the end of the style sheet.'], array_column($sheet->getProblems(), 'message'));
        $this->assertSame(['other'], array_column($sheet->getItems(), 'type'));
    }

    public function testNothingIsRefused(): void
    {
        foreach (['', '}', '{', '@', '\\', '"', "'", '/*', 'url(', '.', '@media', '@media {', '.a\\', "a{b:url(\\", '[class=', ':not(', "\u{FEFF}"] as $css) {
            $sheet = EpubCss::read($css);
            $this->assertIsArray($sheet->getItems(), $css);
        }
    }

    public function testTheUnusedRulesGoAndEveryOtherByteStays(): void
    {
        $css = "\u{FEFF}/* Book styles */\r\n.gone { color: red }\r\np { margin: 0 }\r\n  .gone2, .gone.x {\r\n  color: blue;\r\n}\r\n.kept, .gone { }\r\n.a { } .gone { } .b { }\r\n";

        [$cleaned, $removed] = EpubCss::read($css)->withoutUnusedRules(self::gone(...));

        $this->assertSame("\u{FEFF}/* Book styles */\r\np { margin: 0 }\r\n.kept, .gone { }\r\n.a { }  .b { }\r\n", $cleaned, 'the byte order mark, the comment, CRLF and the rules kept as they were');
        $this->assertSame([
            ['selector' => '.gone', 'offset' => strpos($css, '.gone {')],
            ['selector' => '.gone2, .gone.x', 'offset' => strpos($css, '.gone2')],
            ['selector' => '.gone', 'offset' => strpos($css, '.gone { } .b')],
        ], $removed);
    }

    public function testMixedLineBreaksAndTheEdgesOfTheFile(): void
    {
        $this->assertSame("a {}\nb {}\rc {}", self::cleaned("a {}\n.gone {}\r\nb {}\r.gone {}\rc {}"));
        $this->assertSame("\u{FEFF}.kept {}\n", self::cleaned("\u{FEFF}.gone {}\n.kept {}\n"), 'the first rule after the byte order mark');
        $this->assertSame("p {}\n", self::cleaned("p {}\n.gone {}"), 'the last one, without a line break after it');
        $this->assertSame('', self::cleaned(".gone {}\n\n.gone2 {}\n"), 'neighbours with white space between them go as one stretch');
    }

    public function testBlocksLeftEmptyGoToo(): void
    {
        $sheet = EpubCss::read("@media print {\n  .gone { }\n}\np {}\n");
        [$cleaned, $removed] = $sheet->withoutUnusedRules(self::gone(...));
        $this->assertSame("p {}\n", $cleaned);
        $this->assertSame(['@media print', '.gone'], array_column($removed, 'selector'));

        $this->assertSame('', self::cleaned("@supports (display: grid) { @media print { .gone {} } }\n"), 'nested');
        $this->assertSame("@media print {\n  /* why */\n}\n", self::cleaned("@media print {\n  /* why */\n  .gone { }\n}\n"), 'a comment keeps its block');
        $this->assertSame('@media print {  .kept {} }', self::cleaned('@media print { .gone {} .kept {} }'));
        $this->assertSame("@media print { }\n", self::cleaned("@media print { }\n.gone {}"), 'a block that was empty already stays');
        $this->assertSame('@layer base {  }', self::cleaned('@layer base { .gone {} }'), 'an empty @layer still orders the cascade');
    }

    public function testNothingBeforeTheLastImportGoes(): void
    {
        // CSS ignores an @import after a rule: removing .gone would make it apply
        [$cleaned, $removed] = EpubCss::read(".gone {}\n@import url(late.css);\n.gone2 {}\n")->withoutUnusedRules(self::gone(...));

        $this->assertSame(".gone {}\n@import url(late.css);\n", $cleaned);
        $this->assertSame(['.gone2'], array_column($removed, 'selector'));
        $this->assertSame("@import url(a.css);\n", self::cleaned("@import url(a.css);\n.gone {}\n"), 'an @import first applies already');
        $this->assertSame(".gone {}\n@namespace svg url(http://www.w3.org/2000/svg);\n", self::cleaned(".gone {}\n@namespace svg url(http://www.w3.org/2000/svg);\n"));
        $this->assertSame("@media print { .gone {} }\n@IMPORT 'b.css';\n", self::cleaned("@media print { .gone {} }\n@IMPORT 'b.css';\n"), 'a block before it stays too');
    }

    public function testRulesThatStay(): void
    {
        foreach ([
            'p:not(.gone) {}' => 'only inside :not()',
            '.gone, p {}' => 'a selector of the list requires no unused class',
            ':is(.gone) {}' => 'inside :is()',
            '[class~=gone] {}' => 'an attribute selector',
            '@font-face { src: url(gone.woff) }' => 'no selector',
            '.gone:hover, .kept {}' => 'a selector of the list is used',
            '{ color: red }' => 'no selector at all',
        ] as $css => $why) {
            [$cleaned, $removed] = EpubCss::read($css)->withoutUnusedRules(self::gone(...));
            $this->assertSame($css, $cleaned, $why);
            $this->assertSame([], $removed, $why);
        }
    }

    private static function gone(string $class): bool
    {
        return str_starts_with($class, 'gone');
    }

    private static function cleaned(string $css): string
    {
        return EpubCss::read($css)->withoutUnusedRules(self::gone(...))[0];
    }
}
