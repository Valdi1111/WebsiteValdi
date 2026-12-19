<?php

namespace App\Tests\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Model\Epub\XhtmlPageStructure;
use App\BooksBundle\Model\Epub\XhtmlTokenizer;
use PHPUnit\Framework\TestCase;

/**
 * A page read in its bytes for the split and the merge (README §6.18): the tokens of its markup (a DOCTYPE with an
 * internal subset, comments and CDATA sections holding markup, processing instructions, a ">" in an attribute value,
 * references), its body and anchors, the content on each side of a cut, the elements open there, and the cut moved
 * out of the markup it falls in.
 */
class XhtmlPageStructureTest extends TestCase
{
    private const string PAGE = <<<'XHTML'
        <?xml version="1.0" encoding="UTF-8"?>
        <!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN" "http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd" [ <!ENTITY e "<a href='x'>"> ]>
        <html xmlns="http://www.w3.org/1999/xhtml" xml:lang="it"><head><title>T</title>
        <link rel="stylesheet" href="a.css"/><style type="text/css">p { color: red }</style><script src="s.js"></script>
        </head>
        <body id="top" class="c"><!-- <p id="no"> --><div title="a > b"><p id="one">Uno&nbsp;<a name="n1">due</a><![CDATA[ <b> ]]></p><?pi x?>
        <svg:svg xmlns:svg="http://www.w3.org/2000/svg" id="pic"/></div></body></html>
        XHTML;

    public function testTheTokensOfAPage(): void
    {
        $tokens = [];
        foreach (XhtmlTokenizer::tokens(self::PAGE) as [$type, $offset, $length, $name]) {
            $tokens[] = [$type, $name, substr(self::PAGE, $offset, $length)];
        }

        $this->assertSame([XhtmlTokenizer::PROCESSING_INSTRUCTION, null, '<?xml version="1.0" encoding="UTF-8"?>'], $tokens[0]);
        $this->assertSame(XhtmlTokenizer::DOCTYPE, $tokens[1][0]);
        $this->assertStringEndsWith(' ]>', $tokens[1][2], 'the internal subset, its "<a" and ">" with it');
        $this->assertContains([XhtmlTokenizer::COMMENT, null, '<!-- <p id="no"> -->'], $tokens);
        $this->assertContains([XhtmlTokenizer::START, 'div', '<div title="a > b">'], $tokens);
        $this->assertContains([XhtmlTokenizer::REFERENCE, null, '&nbsp;'], $tokens);
        $this->assertContains([XhtmlTokenizer::CDATA, null, '<![CDATA[ <b> ]]>'], $tokens);
        $this->assertContains([XhtmlTokenizer::EMPTY, 'svg:svg', '<svg:svg xmlns:svg="http://www.w3.org/2000/svg" id="pic"/>'], $tokens);
        $this->assertSame([XhtmlTokenizer::END, 'html', '</html>'], $tokens[array_key_last($tokens)]);
        $this->assertSame('<div>', XhtmlTokenizer::withoutAttributes('<div title="a > b">', ['title']));
        $this->assertSame("<p class='x'>", XhtmlTokenizer::withoutAttributes("<p id=\"a&amp;b\" class='x'>", ['id']));
        $this->assertSame('a&b', XhtmlTokenizer::attribute("<p id=\"a&amp;b\" class='x'>", 'id'));
    }

    public function testTheBodyTheAnchorsAndTheHead(): void
    {
        $page = XhtmlPageStructure::read(self::PAGE);

        $this->assertSame('<body id="top" class="c">', $page->bodyTag());
        $this->assertSame('top', $page->bodyId());
        $this->assertSame('</body>', substr(self::PAGE, $page->bodyEnd, 7));
        $this->assertSame(['top', 'one', 'n1', 'pic'], array_column($page->anchors, 'id'), 'not in the comment; the name of an <a>');
        $this->assertSame(['one', 'n1', 'pic'], array_keys($page->contentAnchors()));
        $this->assertSame(['offset' => strpos(self::PAGE, '<div'), 'length' => 19, 'name' => 'div', 'id' => null], $page->firstChild);
        $this->assertSame([['rel' => 'stylesheet', 'href' => 'a.css']], $page->headLinks);
        $this->assertSame(['p { color: red }'], $page->headStyles);
        $this->assertSame(['s.js'], $page->headScripts);
        $this->assertTrue($page->hasElement('svg'));
        $this->assertFalse($page->hasElement('math'));
        $this->assertSame(7, $page->lineOf(strpos(self::PAGE, '<svg:svg')));
    }

    public function testACut(): void
    {
        // In the text of the <a>: the <div>, the <p> and the <a> are open there
        $page = XhtmlPageStructure::read(self::PAGE, strpos(self::PAGE, 'due'));
        $this->assertTrue($page->cutInBody);
        $this->assertSame(['div', 'p', 'a'], array_column($page->open, 'name'));
        $this->assertTrue($page->contentBefore, 'the text before');
        $this->assertTrue($page->contentAfter);

        // In a reference: at its start
        $page = XhtmlPageStructure::read(self::PAGE, strpos(self::PAGE, 'nbsp'));
        $this->assertSame(strpos(self::PAGE, '&nbsp;'), $page->cut);

        // In the comment before the <div>: nothing before but a comment
        $page = XhtmlPageStructure::read(self::PAGE, strpos(self::PAGE, '<p id="no">'));
        $this->assertSame(strpos(self::PAGE, '<!--'), $page->cut);
        $this->assertSame([], $page->open);
        $this->assertFalse($page->contentBefore);

        // Right after the start tag of the <div>: it is open, but an element open at the cut is no content
        $page = XhtmlPageStructure::read(self::PAGE, strpos(self::PAGE, '<p id="one">'));
        $this->assertSame(['div'], array_column($page->open, 'name'));
        $this->assertFalse($page->contentBefore);

        // After the last element of the body: nothing after
        $page = XhtmlPageStructure::read(self::PAGE, strpos(self::PAGE, '</div>'));
        $this->assertTrue($page->contentBefore);
        $this->assertFalse($page->contentAfter);

        // In the start tag of the body, and in the head: not in the body
        $this->assertFalse(XhtmlPageStructure::read(self::PAGE, strpos(self::PAGE, 'class="c"'))->cutInBody);
        $this->assertFalse(XhtmlPageStructure::read(self::PAGE, strpos(self::PAGE, '<title>'))->cutInBody);
        $this->assertFalse(XhtmlPageStructure::read(self::PAGE, strlen(self::PAGE))->cutInBody);
    }

    public function testMarkupThatCannotBeReadStopsIt(): void
    {
        foreach (['<html><body><p>a</b></body></html>' => 'closes no element', '<html><body><!-- open</body></html>' => 'cannot be read', '<html><head/></html>' => 'no <body>', '<html><body><p>&</p></body></html>' => 'cannot be read'] as $bytes => $message) {
            try {
                XhtmlPageStructure::read($bytes);
                $this->fail(sprintf('%s was read.', $bytes));
            } catch (EditorException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }
}
