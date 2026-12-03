<?php

namespace App\Tests\GamesBundle\Service\Pull;

use App\GamesBundle\Service\Pull\LzStringDecoder;
use PHPUnit\Framework\TestCase;

class LzStringDecoderTest extends TestCase
{
    public function testDecodesTheOutputOfTheJavaScriptLibraryIncludingEmoji(): void
    {
        // Produced by lz-string 1.5.0 compressToUTF16() (tests/HoyoverseBundle/Fixtures/StarRailStation/generate.mjs)
        $sample = json_decode((string) file_get_contents(__DIR__ . '/Fixtures/lz-utf16-sample.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame($sample['plain'], (new LzStringDecoder())->decompressFromUtf16($sample['compressed']));
    }

    public function testReturnsNullForCorruptEmptyOrOversizedInput(): void
    {
        $decoder = new LzStringDecoder();
        $sample = json_decode((string) file_get_contents(__DIR__ . '/Fixtures/lz-utf16-sample.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertNull($decoder->decompressFromUtf16(''));
        $this->assertNull($decoder->decompressFromUtf16('not lz-string at all'));
        $this->assertNull($decoder->decompressFromUtf16("\xff\xfe invalid utf-8"));
        // LZ-String has no checksum: like the JavaScript library, some cuts still decode to a prefix, which the JSON
        // parsing of the importers then rejects. This one does not.
        $this->assertNull($decoder->decompressFromUtf16(mb_substr($sample['compressed'], 0, 20)), 'Truncated input');
        $this->assertNull($decoder->decompressFromUtf16($sample['compressed'], 64), 'Output above the cap');
    }
}
