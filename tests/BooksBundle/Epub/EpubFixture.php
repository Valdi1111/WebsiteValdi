<?php

namespace App\Tests\BooksBundle\Epub;

/**
 * Builds real .epub files in a temporary folder for the tests: the "mimetype" entry first and stored, then
 * META-INF/container.xml pointing to the package document, then the package document and any other entry.
 *
 * The folder is usable as the base path of a Library; call cleanup() in tearDown().
 */
final class EpubFixture
{
    /** A real 1x1 PNG image */
    public const string PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0\x1f\x15\xc4\x89\0\0\0\rIDATx\x9cc\xf8\xcf\xc0\xf0\x1f\0\x05\0\x01\xff\x89\x99=\x1d\0\0\0\0IEND\xaeB`\x82";
    /** Enough of a JPEG for the extractor, which trusts the manifest (not a decodable image) */
    public const string JPEG = "\xFF\xD8\xFF\xE0\0\x10JFIF\0\x01\x01\0\0\x01\0\x01\0\0\xFF\xD9";

    private readonly string $dir;

    public function __construct()
    {
        $dir = sys_get_temp_dir() . '/books-epub-fixture-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0777, true)) {
            throw new \RuntimeException(sprintf('Cannot create the fixture folder "%s".', $dir));
        }
        $this->dir = (string) realpath($dir);
    }

    /**
     * The temporary folder, without a trailing slash.
     */
    public function getDir(): string
    {
        return $this->dir;
    }

    /**
     * Absolute path of a file of the folder, given relative to it ("/Folder/Title.epub").
     */
    public function path(string $relativePath): string
    {
        return $this->dir . '/' . ltrim($relativePath, '/');
    }

    /**
     * Writes an .epub (replacing an existing one) and returns its absolute path.
     *
     * @param string                $opf       content of the package document, written as given (a BOM, broken XML...)
     * @param array<string, string> $entries   other entries, zip entry name => content
     * @param string                $name      file name relative to the folder, sub-folders are created
     * @param string                $opfPath   entry of the package document, as container.xml names it
     * @param string|false|null     $container content of META-INF/container.xml: null for the standard one, false for none
     */
    public function create(
        string            $opf,
        array             $entries = [],
        string            $name = 'book.epub',
        string            $opfPath = 'OEBPS/content.opf',
        string|false|null $container = null,
    ): string {
        $path = $this->path($name);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        if (is_file($path)) {
            unlink($path);
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException(sprintf('Cannot create the fixture "%s".', $path));
        }
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->setCompressionName('mimetype', \ZipArchive::CM_STORE);
        if ($container !== false) {
            $zip->addFromString('META-INF/container.xml', $container ?? self::container($opfPath));
        }
        $zip->addFromString($opfPath, $opf);
        foreach ($entries as $entry => $content) {
            $zip->addFromString($entry, $content);
        }
        $zip->close();
        // A rewritten file must not be answered from the stat cache
        clearstatcache(true, $path);

        return $path;
    }

    /**
     * Writes any file (not an EPUB) in the folder and returns its absolute path.
     */
    public function createFile(string $name, string $content): string
    {
        $path = $this->path($name);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * The standard META-INF/container.xml naming one package document.
     */
    public static function container(string $opfPath): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container">
              <rootfiles>
                <rootfile full-path="{$opfPath}" media-type="application/oebps-package+xml"/>
              </rootfiles>
            </container>
            XML;
    }

    /**
     * A package document with the usual namespaces declared (dc:, opf:, dcterms:).
     *
     * @param string $metadata   children of <metadata>
     * @param string $manifest   children of <manifest>
     * @param string $guide      children of <guide>; no <guide> element when empty
     * @param string $attributes other attributes of <package> (unique-identifier="...")
     */
    public static function opf(string $metadata = '', string $manifest = '', string $guide = '', string $version = '3.0', string $attributes = ''): string
    {
        $guide = $guide === '' ? '' : "<guide>{$guide}</guide>";

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <package xmlns="http://www.idpf.org/2007/opf" version="{$version}" {$attributes}>
              <metadata xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:opf="http://www.idpf.org/2007/opf" xmlns:dcterms="http://purl.org/dc/terms/">
                {$metadata}
              </metadata>
              <manifest>
                {$manifest}
              </manifest>
              <spine/>
              {$guide}
            </package>
            XML;
    }

    /**
     * Removes the folder and everything in it (links are removed, never followed).
     */
    public function cleanup(): void
    {
        self::remove($this->dir);
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $child) {
            if ($child !== '.' && $child !== '..') {
                self::remove($path . '/' . $child);
            }
        }
        rmdir($path);
    }
}
