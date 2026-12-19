<?php

namespace App\Tests\BooksBundle\Model\Epub;

use App\BooksBundle\Model\Epub\EpubPageMarkup;
use App\BooksBundle\Model\Epub\EpubTextPositions;
use PHPUnit\Framework\TestCase;

/**
 * The start tags of a page read for the reports (README §6.16): its ids (an <a name> too), the words of its class
 * attributes at their offsets, its links to itself, its <style> elements and its inline scripts; nothing from
 * comments, CDATA sections, scripts or the DOCTYPE; and the positions of the editor (EpubTextPositions) for the offsets
 * found, counted from the one before along a line.
 */
class EpubPageMarkupTest extends TestCase
{
    private const string PAGE = <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <!DOCTYPE html [ <!ENTITY x "<p id='doctype'>"> ]>
        <html xmlns="http://www.w3.org/1999/xhtml" xmlns:xlink="http://www.w3.org/1999/xlink"><head><title>T</title>
        <style type="text/css">/*<![CDATA[*/ .a > .b { } /*]]>*/</style>
        </head>
        <body><p id="one" class="  big
          intro "><a name="old"/><span name="no">x</span><b xml:id="two" class='x&#32;y'>b</b></p>
        <!-- <p id="commented" class="commented"><a href="#commented">c</a></p> -->
        <![CDATA[ <p id="cdata" class="cdata"/> ]]>
        <script>//<![CDATA[
        var p = '<p id="script" class="script"><a href="#script">s</a></p>';
        //]]></script>
        <script src="a.js"/><script src="b.js">  </script>
        <p><a href="#one">1</a> <a href=" #two ">2</a> <a href="page.xhtml#one">page</a> <svg><use xlink:href="#old"/></svg></p>
        </body></html>
        XML;

    public function testIdsClassesLinksToItselfAndStyles(): void
    {
        $markup = EpubPageMarkup::read(self::PAGE);

        $this->assertSame(['one' => true, 'old' => true, 'two' => true], $markup->ids);
        $this->assertSame(['big', 'intro', 'x', 'y'], array_column($markup->classes, 'name'));
        $this->assertSame(strpos(self::PAGE, 'big'), $markup->classes[0]['offset']);
        $this->assertSame(strpos(self::PAGE, 'intro'), $markup->classes[1]['offset']);
        $this->assertSame(strpos(self::PAGE, 'x&#32;y'), $markup->classes[2]['offset'], 'a character reference for a space: both words at its offset');
        $this->assertSame(['#one', '#two', '#old'], array_column($markup->selfLinks, 'href'));
        $this->assertSame(strpos(self::PAGE, '#two'), $markup->selfLinks[1]['offset'], 'after the white space before it');

        $this->assertSame(1, $markup->inlineScripts, 'not an empty <script> nor one with only white space');
        $this->assertCount(1, $markup->styles);
        [$start, $end] = $markup->styles[0];
        $this->assertSame('/*<![CDATA[*/ .a > .b { } /*]]>*/', substr(self::PAGE, $start, $end - $start));
        $this->assertSame('/*' . str_repeat(' ', 9) . '*/ .a > .b { } /*' . str_repeat(' ', 3) . '*/', EpubPageMarkup::styleCss(self::PAGE, $start, $end), 'the same length: the offsets stay those of the page');
    }

    public function testThePositionsOfTheEditor(): void
    {
        $bytes = "\u{FEFF}a\r\nb😀c\rd\ne";
        $positions = new EpubTextPositions($bytes);

        $this->assertSame([1, 1], $positions->position(3), 'the byte order mark is no column');
        $this->assertSame([1, 2], $positions->position(4));
        $this->assertSame([2, 1], $positions->position(6), '"\r\n" is one line break');
        $this->assertSame([2, 4], $positions->position(strpos($bytes, 'c')), 'the emoji is two UTF-16 units');
        $this->assertSame([3, 1], $positions->position(strpos($bytes, 'd')), 'a lone "\r" breaks a line too');
        $this->assertSame([4, 1], $positions->position(strpos($bytes, 'e')));
        $this->assertSame([4, 2], $positions->position(1000), 'at most the end');
        $this->assertSame(4, $positions->line(strlen($bytes)));
    }

    public function testPositionsAlongALineInAnyOrder(): void
    {
        $line = str_repeat('aé😀 ', 2000);
        $bytes = "first\n" . $line;
        $offsets = [];
        for ($offset = 6; $offset < strlen($bytes); $offset += strlen('aé😀 ') * 37) {
            $offsets[] = $offset;
        }
        $expected = array_map(static fn (int $offset): array => [2, intdiv(strlen(mb_convert_encoding(substr($bytes, 6, $offset - 6), 'UTF-16LE', 'UTF-8')), 2) + 1], $offsets);

        $inOrder = new EpubTextPositions($bytes);
        $this->assertSame($expected, array_map($inOrder->position(...), $offsets), 'each from the one before');
        $shuffled = $offsets;
        shuffle($shuffled);
        $anyOrder = new EpubTextPositions($bytes);
        $positions = array_combine($shuffled, array_map($anyOrder->position(...), $shuffled));
        $this->assertSame($expected, array_map(static fn (int $offset): array => $positions[$offset], $offsets), 'from the start of the line when it is behind');
        $this->assertSame([1, 1], $anyOrder->position(0), 'another line');
        $this->assertSame(2, $anyOrder->line(strlen($bytes) - 1));
    }
}
