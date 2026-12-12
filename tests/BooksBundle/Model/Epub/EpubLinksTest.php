<?php

namespace App\Tests\BooksBundle\Model\Epub;

use App\BooksBundle\Model\Epub\EpubLinks;
use PHPUnit\Framework\TestCase;

/**
 * The references of a file found in its bytes (README §6.10): where each one is, what it means, and the bytes a new
 * href takes in each place, so a rename changes nothing else.
 */
class EpubLinksTest extends TestCase
{
    private const string PAGE = <<<'XHTML'
        <?xml version="1.0" encoding="UTF-8"?>
        <!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN" "http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd" [ <!ENTITY e "<a href='doctype.xhtml'>"> ]>
        <html xmlns="http://www.w3.org/1999/xhtml"><head><link href='../Styles/a&amp;b.css' rel="stylesheet"/>
        <style type="text/css">/*<![CDATA[*/ p { background: url("../Images/bg.png") } /* url(comment.png) */ /*]]>*/</style>
        <script type="text/javascript">var s = '<a href="script.xhtml">';</script>
        </head><body><!-- <a href="comment.xhtml"> --><![CDATA[ <a href="cdata.xhtml"> ]]>
        <p style="background: url(&quot;../Images/q.png&quot;); border-image: url(../Images/u.png)">&nbsp;<a href="chapter2.xhtml#n1">x</a><a href="#self">y</a></p>
        <img srcset="../Images/a.png 1x, ../Images/b,c.png 2x,../Images/d.png" src="../Images/a.png?v=1"/>
        <svg xmlns:xlink="http://www.w3.org/1999/xlink"><image xlink:href="../Images/s.svg"/><use xlink:href="#x"/></svg>
        <a href="http://example.com/a.xhtml">e</a><a href="mailto:a@b.c">m</a><img src="data:image/png;base64,AAAA"/>
        <video poster="../Images/p.jpg" src="../Video/v.mp4"/><object data="../Misc/o.svg" type="image/svg+xml"/>
        </body></html>
        XHTML;

    public function testTheReferencesOfAPage(): void
    {
        $references = EpubLinks::find(self::PAGE, 'OEBPS/Text/page.xhtml', EpubLinks::KIND_XML);

        $this->assertSame([
            [3, '../Styles/a&amp;b.css', '../Styles/a&b.css', 'OEBPS/Styles/a&b.css', ''],
            [4, '../Images/bg.png', '../Images/bg.png', 'OEBPS/Images/bg.png', ''],
            [7, '../Images/q.png', '../Images/q.png', 'OEBPS/Images/q.png', ''],
            [7, '../Images/u.png', '../Images/u.png', 'OEBPS/Images/u.png', ''],
            [7, 'chapter2.xhtml#n1', 'chapter2.xhtml#n1', 'OEBPS/Text/chapter2.xhtml', '#n1'],
            [8, '../Images/a.png', '../Images/a.png', 'OEBPS/Images/a.png', ''],
            [8, '../Images/b,c.png', '../Images/b,c.png', 'OEBPS/Images/b,c.png', ''],
            [8, '../Images/d.png', '../Images/d.png', 'OEBPS/Images/d.png', ''],
            [8, '../Images/a.png?v=1', '../Images/a.png?v=1', 'OEBPS/Images/a.png', '?v=1'],
            [9, '../Images/s.svg', '../Images/s.svg', 'OEBPS/Images/s.svg', ''],
            [11, '../Images/p.jpg', '../Images/p.jpg', 'OEBPS/Images/p.jpg', ''],
            [11, '../Video/v.mp4', '../Video/v.mp4', 'OEBPS/Video/v.mp4', ''],
            [11, '../Misc/o.svg', '../Misc/o.svg', 'OEBPS/Misc/o.svg', ''],
        ], array_map(static fn (array $reference): array => [
            $reference['line'],
            substr(self::PAGE, $reference['offset'], $reference['length']),
            $reference['href'],
            $reference['path'],
            $reference['suffix'],
        ], $references), 'nothing from the DOCTYPE, the script, comments and CDATA; no link to the page itself, a site, mail or data:');
    }

    public function testTheReferencesOfAStyleSheet(): void
    {
        $css = "@import 'base.css';\n@import url(\"other.css\");\n/* url(no.png) */\np { background: url( ../Images/a.png ); src: url('../Fonts/f.ttf') format('truetype'), url(data:font/woff;base64,AA); }\n";

        $references = EpubLinks::find($css, 'OEBPS/Styles/s.css', EpubLinks::KIND_CSS);

        $this->assertSame([
            [1, 'base.css', 'OEBPS/Styles/base.css'],
            [2, 'other.css', 'OEBPS/Styles/other.css'],
            [4, '../Images/a.png', 'OEBPS/Images/a.png'],
            [4, '../Fonts/f.ttf', 'OEBPS/Fonts/f.ttf'],
        ], array_map(static fn (array $reference): array => [$reference['line'], substr($css, $reference['offset'], $reference['length']), $reference['path']], $references));
    }

    public function testEncryptionUrisAreFromTheRootOfTheBook(): void
    {
        $xml = '<encryption xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><EncryptedData><CipherData><CipherReference URI="OEBPS/Fonts/a%20b.ttf"/></CipherData></EncryptedData></encryption>';

        $references = EpubLinks::find($xml, 'META-INF/encryption.xml', EpubLinks::KIND_ENCRYPTION);

        $this->assertCount(1, $references);
        $this->assertSame('OEBPS/Fonts/a b.ttf', $references[0]['path']);
    }

    public function testANewHrefIsEscapedForItsPlace(): void
    {
        $href = "Images/Tom%20&%20Jerry's%20(2).png#x";
        $first = static fn (string $bytes, string $kind = EpubLinks::KIND_XML): array => EpubLinks::find($bytes, 'OEBPS/a.xhtml', $kind)[0];

        $this->assertSame("Images/Tom%20&amp;%20Jerry's%20(2).png#x", EpubLinks::encode($first('<a href="b.xhtml"/>'), $href));
        $this->assertSame('Images/Tom%20&amp;%20Jerry&apos;s%20(2).png#x', EpubLinks::encode($first("<a href='b.xhtml'/>"), $href));
        $this->assertSame("Images/Tom%20&%20Jerry's%20(2).png#x", EpubLinks::encode($first('p { background: url("b.png") }', EpubLinks::KIND_CSS), $href));
        $this->assertSame('Images/Tom%20&%20Jerry%27s%20(2).png#x', EpubLinks::encode($first("p { background: url('b.png') }", EpubLinks::KIND_CSS), $href));
        $this->assertSame('Images/Tom%20&%20Jerry%27s%20%282%29.png#x', EpubLinks::encode($first('p { background: url(b.png) }', EpubLinks::KIND_CSS), $href));
        $this->assertSame('Images/Tom%20%26%20Jerry%27s%20%282%29.png#x', EpubLinks::encode($first('<style>p { background: url(b.png) }</style>'), $href), 'in a <style>, & means XML');
        $this->assertSame('Images/Tom%20&amp;%20Jerry%27s%20(2).png#x', EpubLinks::encode($first("<p style=\"background: url('b.png')\"/>"), $href));
        $this->assertSame("Images/Tom%20&amp;%20Jerry's%20(2).png#x", EpubLinks::encode($first('<p style="background: url(&quot;b.png&quot;)"/>'), $href));
    }

    public function testWhatAnHrefPointsTo(): void
    {
        $this->assertSame(['OEBPS/Text/b c.xhtml', '#n?'], EpubLinks::target('OEBPS/Text', 'b%20c.xhtml#n?'));
        $this->assertSame(['OEBPS/Images/a.png', '?v=2#x'], EpubLinks::target('OEBPS/Text', '../Images/a.png?v=2#x'));
        $this->assertSame(['', ''], EpubLinks::target('OEBPS/Text', '#n'));
        $this->assertSame(['', ''], EpubLinks::target('OEBPS/Text', '//example.com/a.png'));
        $this->assertSame(['', ''], EpubLinks::target('OEBPS/Text', 'https://example.com/a.png'));
        $this->assertSame(['', ''], EpubLinks::target('OEBPS/Text', ''));
    }

    public function testTheKindOfAFile(): void
    {
        $this->assertSame(EpubLinks::KIND_ENCRYPTION, EpubLinks::kindOf('META-INF/encryption.xml', 'application/xml', true));
        $this->assertSame(EpubLinks::KIND_CSS, EpubLinks::kindOf('OEBPS/a.CSS', 'text/css', false));
        $this->assertSame(EpubLinks::KIND_XML, EpubLinks::kindOf('OEBPS/a.xhtml', 'application/xhtml+xml', true));
        $this->assertNull(EpubLinks::kindOf('OEBPS/a.js', 'text/javascript', false));
    }
}
