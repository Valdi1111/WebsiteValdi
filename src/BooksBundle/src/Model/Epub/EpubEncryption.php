<?php

namespace App\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Service\Epub\EpubPackageReader;

/**
 * META-INF/encryption.xml of an EPUB, parsed: which entries are encrypted, and with which algorithm.
 *
 * Only the two font obfuscation algorithms are understood (they hide a font from casual copying, the key is in the
 * book itself): IDPF and Adobe. Any other algorithm is real encryption (DRM), which the editor refuses to open.
 */
final class EpubEncryption
{
    public const string PATH = 'META-INF/encryption.xml';
    public const string IDPF_FONT_OBFUSCATION = 'http://www.idpf.org/2008/embedding';
    public const string ADOBE_FONT_OBFUSCATION = 'http://ns.adobe.com/pdf/enc#RC';

    private const string NS_ENC = 'http://www.w3.org/2001/04/xmlenc#';

    /**
     * @param array<string, string> $algorithms entry name => algorithm URI
     */
    private function __construct(private readonly array $algorithms)
    {
    }

    /**
     * Nothing encrypted.
     */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * Reads META-INF/encryption.xml; a book without one has nothing encrypted.
     *
     * @throws EpubReadException when the file exists but is not well-formed XML
     */
    public static function read(EpubEntryReader $source): self
    {
        $xml = $source->read(self::PATH);
        if ($xml === null) {
            return new self([]);
        }
        $document = EpubPackageReader::loadXml($xml, self::PATH);
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('enc', self::NS_ENC);

        $algorithms = [];
        foreach ($xpath->query('//*[local-name()="EncryptedData"]') as $data) {
            /** @var \DOMElement $data */
            $method = $xpath->query('*[local-name()="EncryptionMethod"]', $data)->item(0);
            $reference = $xpath->query('*[local-name()="CipherData"]/*[local-name()="CipherReference"]', $data)->item(0);
            if (!$method instanceof \DOMElement || !$reference instanceof \DOMElement) {
                continue;
            }
            $uri = $reference->getAttribute('URI');
            if ($uri === '') {
                continue;
            }
            // URIs are relative to the root of the container
            $algorithms[EpubPackage::resolveHref('', $uri)] = trim($method->getAttribute('Algorithm'));
        }

        return new self($algorithms);
    }

    /**
     * Entries encrypted with something else than font obfuscation (DRM), with their algorithm.
     *
     * @return array<string, string>
     */
    public function getDrmEntries(): array
    {
        return array_filter($this->algorithms, static fn (string $algorithm): bool => !self::isFontObfuscation($algorithm));
    }

    /**
     * The font obfuscation algorithm of an entry, or null when the entry is not an obfuscated font.
     */
    public function getObfuscation(string $name): ?string
    {
        foreach ($this->algorithms as $entry => $algorithm) {
            if (self::isFontObfuscation($algorithm) && strcasecmp($entry, $name) === 0) {
                return $algorithm;
            }
        }

        return null;
    }

    public static function isFontObfuscation(string $algorithm): bool
    {
        return $algorithm === self::IDPF_FONT_OBFUSCATION || $algorithm === self::ADOBE_FONT_OBFUSCATION;
    }
}
