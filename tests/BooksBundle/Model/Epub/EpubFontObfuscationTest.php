<?php

namespace App\Tests\BooksBundle\Model\Epub;

use App\BooksBundle\Model\Epub\EpubEncryption;
use App\BooksBundle\Model\Epub\EpubFontObfuscation;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\TestCase;

/**
 * Font de-obfuscation for the editor's preview, as foliate and Sigil do it: IDPF with the SHA-1 of the unique
 * identifier without white space over 1040 bytes, Adobe with the UUID of the first identifier that ends with one over
 * 1024 bytes; the rest of the font untouched, and nothing changed without a key or for another algorithm.
 */
class EpubFontObfuscationTest extends TestCase
{
    public function testIdpfUsesTheSha1OfTheUniqueIdentifierWithoutWhiteSpace(): void
    {
        $package = self::package('<dc:identifier id="other">urn:isbn:111</dc:identifier><dc:identifier id="uid"> urn:uuid:ab cd&#10;ef </dc:identifier>');
        $font = random_bytes(3000);
        $key = sha1('urn:uuid:abcdef', true);

        $obfuscated = self::xor($font, $key, 1040);

        $this->assertSame($key, EpubFontObfuscation::idpfKey($package));
        $this->assertSame($font, EpubFontObfuscation::deobfuscate($obfuscated, EpubEncryption::IDPF_FONT_OBFUSCATION, $package));
        $this->assertSame(substr($font, 1040), substr($obfuscated, 1040), 'only the first 1040 bytes are obfuscated');
    }

    public function testWithoutAUniqueIdentifierTheFirstIdentifierIsUsed(): void
    {
        $package = self::package('<dc:identifier>first</dc:identifier><dc:identifier>second</dc:identifier>', uniqueIdentifier: '');

        $this->assertSame(sha1('first', true), EpubFontObfuscation::idpfKey($package));
    }

    public function testAdobeUsesTheUuidOfTheFirstIdentifierThatEndsWithOne(): void
    {
        $package = self::package('<dc:identifier id="uid">urn:isbn:111</dc:identifier><dc:identifier>urn:uuid:0F1E2D3C-4B5A-6978-8796-A5B4C3D2E1F0</dc:identifier>');
        $font = random_bytes(500);
        $key = hex2bin('0f1e2d3c4b5a69788796a5b4c3d2e1f0');

        $this->assertSame($key, EpubFontObfuscation::adobeKey($package));
        $this->assertSame($font, EpubFontObfuscation::deobfuscate(self::xor($font, $key, 1024), EpubEncryption::ADOBE_FONT_OBFUSCATION, $package));
    }

    public function testNothingChangesWithoutAKeyOrForAnotherAlgorithm(): void
    {
        $font = random_bytes(100);
        $noUuid = self::package('<dc:identifier id="uid">urn:isbn:111</dc:identifier>');
        $noIdentifier = self::package('', uniqueIdentifier: '');

        $this->assertSame($font, EpubFontObfuscation::deobfuscate($font, EpubEncryption::ADOBE_FONT_OBFUSCATION, $noUuid));
        $this->assertSame($font, EpubFontObfuscation::deobfuscate($font, EpubEncryption::IDPF_FONT_OBFUSCATION, $noIdentifier));
        $this->assertSame($font, EpubFontObfuscation::deobfuscate($font, 'http://www.w3.org/2001/04/xmlenc#aes128-cbc', $noUuid));
        $this->assertSame('', EpubFontObfuscation::deobfuscate('', EpubEncryption::IDPF_FONT_OBFUSCATION, $noUuid));
    }

    private static function xor(string $content, string $key, int $length): string
    {
        for ($i = 0; $i < min($length, strlen($content)); $i++) {
            $content[$i] = $content[$i] ^ $key[$i % strlen($key)];
        }

        return $content;
    }

    private static function package(string $identifiers, string $uniqueIdentifier = 'uid'): EpubPackage
    {
        $fixture = new EpubFixture();
        try {
            $attributes = $uniqueIdentifier === '' ? '' : sprintf('unique-identifier="%s"', $uniqueIdentifier);
            $epub = $fixture->create(EpubFixture::opf($identifiers . '<dc:title>T</dc:title>', attributes: $attributes));
            $archive = \App\BooksBundle\Model\Epub\EpubArchive::open($epub);
            $package = (new EpubPackageReader())->read($archive);
            $archive->close();

            return $package;
        } finally {
            $fixture->cleanup();
        }
    }
}
