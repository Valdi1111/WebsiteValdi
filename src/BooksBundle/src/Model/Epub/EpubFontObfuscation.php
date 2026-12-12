<?php

namespace App\BooksBundle\Model\Epub;

/**
 * Font obfuscation of the EPUB container (https://www.w3.org/publishing/epub32/epub-ocf.html#sec-resource-obfuscation):
 * the first bytes of a font are XORed with a key that comes from the book itself. The same XOR obfuscates and
 * de-obfuscates. As foliate (epub.js, deobfuscators) and Sigil do:
 * - IDPF: the SHA-1 of the unique identifier (the element named by the package's "unique-identifier", else the first
 *   dc:identifier) without spaces, tabs or line breaks; the first 1040 bytes;
 * - Adobe: the 16 bytes of the first dc:identifier that ends with a UUID; the first 1024 bytes.
 *
 * Only the editor's preview uses it: on disk the fonts stay obfuscated, encryption.xml stays as it is, and the
 * readers (foliate) de-obfuscate them themselves.
 */
final class EpubFontObfuscation
{
    private const int IDPF_LENGTH = 1040;
    private const int ADOBE_LENGTH = 1024;

    /**
     * The font as it was before obfuscation; the content unchanged when the algorithm is unknown or the book has no
     * key for it.
     */
    public static function deobfuscate(string $content, string $algorithm, EpubPackage $package): string
    {
        return match ($algorithm) {
            EpubEncryption::IDPF_FONT_OBFUSCATION => self::xor($content, self::idpfKey($package), self::IDPF_LENGTH),
            EpubEncryption::ADOBE_FONT_OBFUSCATION => self::xor($content, self::adobeKey($package), self::ADOBE_LENGTH),
            default => $content,
        };
    }

    /**
     * The key of the IDPF algorithm (20 bytes), or null without an identifier.
     */
    public static function idpfKey(EpubPackage $package): ?string
    {
        $identifier = self::uniqueIdentifier($package);
        if ($identifier === null) {
            return null;
        }

        return sha1(str_replace([' ', "\t", "\r", "\n"], '', $identifier), true);
    }

    /**
     * The key of the Adobe algorithm (16 bytes), or null when no identifier is a UUID.
     */
    public static function adobeKey(EpubPackage $package): ?string
    {
        foreach ($package->xpath->query('//*[local-name()="identifier" and namespace-uri()="' . EpubPackage::NS_DC . '"]') as $element) {
            $parts = explode(':', trim($element->textContent));
            $last = strtolower(end($parts));
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $last)) {
                return (string) hex2bin(str_replace('-', '', $last));
            }
        }

        return null;
    }

    private static function uniqueIdentifier(EpubPackage $package): ?string
    {
        if ($package->uniqueIdentifierId !== '') {
            foreach ($package->xpath->query('//*[@id]') as $element) {
                /** @var \DOMElement $element */
                if ($element->getAttribute('id') === $package->uniqueIdentifierId) {
                    return trim($element->textContent);
                }
            }
        }
        $first = $package->xpath->query('//*[local-name()="identifier" and namespace-uri()="' . EpubPackage::NS_DC . '"]')->item(0);

        return $first === null ? null : trim($first->textContent);
    }

    private static function xor(string $content, ?string $key, int $length): string
    {
        if ($key === null || $key === '') {
            return $content;
        }
        $length = min($length, strlen($content));
        $keyLength = strlen($key);
        for ($i = 0; $i < $length; $i++) {
            $content[$i] = $content[$i] ^ $key[$i % $keyLength];
        }

        return $content;
    }
}
