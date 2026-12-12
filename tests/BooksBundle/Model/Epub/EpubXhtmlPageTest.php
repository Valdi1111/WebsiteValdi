<?php

namespace App\Tests\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Model\Epub\EpubXhtmlPage;
use PHPUnit\Framework\TestCase;

/**
 * The headings of a page for the table of contents: found by DOM, matched with their start tags in the bytes (the
 * comments, CDATA sections and processing instructions skipped, <hr>, <head>, <header> not taken for headings, a ">"
 * inside a quoted value), and refused when the two do not agree (an internal entity in an id); named entities read
 * but kept in the bytes, where the ids are added and nothing else changes.
 */
class EpubXhtmlPageTest extends TestCase
{
    private const string PAGE = <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <?xml-stylesheet href="a.css"?>
        <html xmlns="http://www.w3.org/1999/xhtml"><head><title>T</title></head>
        <body><header><hr/></header>
        <!-- <h1>comment</h1> -->
        <script><![CDATA[ document.write("<h1>x</h1>") ]]></script>
        <h1 data-x="1 > 0" id='first'>One</h1>
        <h4
           class="a">Four
        </h4>
        </body></html>
        XML;

    public function testTheHeadingsAreMatchedWithTheirStartTags(): void
    {
        $page = EpubXhtmlPage::read('p.xhtml', self::PAGE);

        $this->assertSame([
            ['level' => 1, 'title' => 'One', 'id' => 'first', 'line' => 7],
            ['level' => 4, 'title' => 'Four', 'id' => null, 'line' => 8],
        ], array_map(static fn (array $heading): array => ['level' => $heading['level'], 'title' => $heading['title'], 'id' => $heading['id'], 'line' => $heading['line']], $page->headings));
        $this->assertTrue($page->hasId('first'));
        $this->assertSame([1 => 'toc-1'], $page->proposeIds());
        $this->assertSame(str_replace('<h4', '<h4 id="toc-1"', self::PAGE), $page->withIds([1 => 'toc-1']));
    }

    public function testAPageWhoseHeadingsTheTextDoesNotTellLikeDomIsRefused(): void
    {
        // An entity of the internal subset in an id: DOM reads "chap1", the bytes say "&c;1"
        $page = '<?xml version="1.0"?><!DOCTYPE html [<!ENTITY c "chap">]><html xmlns="http://www.w3.org/1999/xhtml"><body><h1 id="&c;1">Seen</h1></body></html>';

        $this->expectException(EditorException::class);
        $this->expectExceptionMessage('cannot be matched');
        EpubXhtmlPage::read('p.xhtml', $page);
    }

    public function testAPageThatIsNotUtf8OrNotWellFormedIsRefused(): void
    {
        foreach (["<html><body><h1>\xE9t\xE9</h1></body></html>", '<html><body><h1>Open</body></html>'] as $bytes) {
            try {
                EpubXhtmlPage::read('p.xhtml', $bytes);
                $this->fail('The page was read.');
            } catch (EditorException $e) {
                $this->assertStringContainsString('p.xhtml', $e->getMessage());
            }
        }
    }

    public function testNamedEntitiesAreReadButNeverWritten(): void
    {
        $bytes = "<!DOCTYPE html>\r\n<html xmlns=\"http://www.w3.org/1999/xhtml\"><body><h2>A&nbsp;&mdash;&nbsp;B</h2></body></html>";

        $page = EpubXhtmlPage::read('p.xhtml', $bytes);

        $this->assertSame('A — B', $page->headings[0]['title']);
        $this->assertSame(str_replace('<h2>', '<h2 id="x">', $bytes), $page->withIds([0 => 'x']));
    }
}
