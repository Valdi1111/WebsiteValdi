<?php

namespace App\Tests\BooksBundle\Model\Epub;

use App\BooksBundle\Model\Epub\EpubText;
use PHPUnit\Framework\TestCase;

/**
 * The text of a file for the changes made on the server: "\n" line breaks and no byte order mark to work on, both
 * put back when written; no text for bytes that are not UTF-8.
 */
class EpubTextTest extends TestCase
{
    public function testAPlainFileComesBackAsItWas(): void
    {
        $text = EpubText::decode("<p>è</p>\n<p>日本</p>\n");

        $this->assertNotNull($text);
        $this->assertSame("<p>è</p>\n<p>日本</p>\n", $text->text);
        $this->assertFalse($text->bom);
        $this->assertFalse($text->crlf);
        $this->assertSame("<p>a</p>\n", $text->encode("<p>a</p>\n"));
    }

    public function testWindowsLineBreaksAndTheByteOrderMarkAreKept(): void
    {
        $text = EpubText::decode("\u{FEFF}<a>\r\n<b/>\r\n</a>");

        $this->assertNotNull($text);
        $this->assertSame("<a>\n<b/>\n</a>", $text->text);
        $this->assertTrue($text->bom);
        $this->assertTrue($text->crlf);
        $this->assertSame("\u{FEFF}<a>\r\n<c/>\r\n</a>", $text->encode("<a>\n<c/>\n</a>"));
        $this->assertSame("\u{FEFF}x\r\ny", $text->encode("x\r\ny"), 'no "\r\r\n" from a text that already has them');
    }

    public function testOldMacLineBreaksBecomeNewLines(): void
    {
        $this->assertSame("a\nb", EpubText::decode("a\rb")?->text);
    }

    public function testBytesThatAreNotUtf8HaveNoText(): void
    {
        $this->assertNull(EpubText::decode("caf\xE9"));
    }
}
