<?php

namespace App\BooksBundle\Service\Editor;

use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;

/**
 * Rebuilds an .epub from a working copy, and puts it in place of the book's file.
 *
 * The zip follows the EPUB container rules, whatever the original file did:
 * - the first entry is "mimetype", stored (not compressed), without extra field, holding exactly
 *   "application/epub+zip" (the working copy's mimetype file is not trusted);
 * - then META-INF/container.xml, then every other entry in its original order;
 * - images and fonts that are already compressed (JPEG, PNG, GIF, WebP, WOFF, WOFF2) are stored as they are,
 *   everything else is deflated: much faster on the Raspberry Pi, and allowed by the EPUB specification.
 *
 * The new file is written next to the book (so the final rename() is atomic) under a name that does not end in
 * ".epub" ("find new" would list it), and checked before it replaces anything: its first bytes are read raw, so the
 * check does not depend on the libzip of the server.
 */
class EpubPacker
{
    public const string MIMETYPE = 'application/epub+zip';
    private const string CONTAINER = 'META-INF/container.xml';
    private const array STORED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'woff', 'woff2'];

    /**
     * Builds the new .epub next to $epubPath and returns the path of that temporary file (the caller renames it
     * with replace(), or removes it).
     *
     * @throws EpubReadException when a file of the working copy is missing or the zip cannot be written or checked
     */
    public function pack(EpubWorkingCopy $copy, string $epubPath): string
    {
        $temporary = sprintf('%s/.%s.editor-tmp', dirname($epubPath), basename($epubPath));
        @unlink($temporary);

        $names = array_column($copy->getEntries(), 'name');
        $ordered = [];
        if (in_array(self::CONTAINER, $names, true)) {
            $ordered[] = self::CONTAINER;
        }
        foreach ($names as $name) {
            if ($name !== 'mimetype' && $name !== self::CONTAINER) {
                $ordered[] = $name;
            }
        }

        try {
            $zip = new \ZipArchive();
            if ($zip->open($temporary, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
                throw new EpubReadException('The new file of the book cannot be created next to it.');
            }
            $zip->addFromString('mimetype', self::MIMETYPE);
            $zip->setCompressionName('mimetype', \ZipArchive::CM_STORE);
            foreach ($ordered as $name) {
                $path = $copy->pathOf($name);
                if (!is_file($path)) {
                    $zip->close();
                    throw new EpubReadException(sprintf('The file "%s" of the working copy is missing.', $name));
                }
                $zip->addFile($path, $name);
                $zip->setCompressionName($name, self::isStored($name) ? \ZipArchive::CM_STORE : \ZipArchive::CM_DEFLATE);
            }
            if (!$zip->close()) {
                throw new EpubReadException('The new file of the book cannot be written: ' . $zip->getStatusString());
            }
            chmod($temporary, 0664);
            $this->check($temporary, ['mimetype', ...$ordered]);
        } catch (\Throwable $e) {
            @unlink($temporary);
            throw $e;
        }

        return $temporary;
    }

    /**
     * Puts the new file in place of the book: with $backup, the current file is first copied to "<name>.bak"
     * (a copy, so the book never disappears), then one atomic rename() replaces it.
     */
    public function replace(string $temporary, string $epubPath, bool $backup): void
    {
        if ($backup) {
            $bak = $epubPath . '.bak';
            if (!copy($epubPath, $bak)) {
                @unlink($temporary);
                throw new \RuntimeException('The backup copy of the book cannot be written.');
            }
            @chmod($bak, 0664);
        }
        if (!rename($temporary, $epubPath)) {
            @unlink($temporary);
            throw new \RuntimeException('The new file cannot replace the book.');
        }
        clearstatcache(true, $epubPath);
    }

    public static function isStored(string $name): bool
    {
        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::STORED_EXTENSIONS, true);
    }

    /**
     * Checks a written .epub: the raw local header of its first entry (mimetype, stored, no extra field, no data
     * descriptor, the exact content), then the whole archive with libzip's consistency check and its entry names.
     *
     * @param list<string> $expectedNames
     *
     * @throws EpubReadException
     */
    public function check(string $path, array $expectedNames): void
    {
        $handle = fopen($path, 'rb');
        $header = $handle === false ? false : fread($handle, 30 + 8 + strlen(self::MIMETYPE));
        if ($handle !== false) {
            fclose($handle);
        }
        if ($header === false || strlen($header) < 58) {
            throw new EpubReadException('The new file of the book is truncated.');
        }
        $local = unpack('Vsignature/vversion/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vnameLength/vextraLength', $header);
        $valid = $local['signature'] === 0x04034b50
            && ($local['flags'] & 0x0009) === 0
            && $local['method'] === 0
            && $local['nameLength'] === 8
            && $local['extraLength'] === 0
            && $local['compressed'] === strlen(self::MIMETYPE)
            && substr($header, 30, 8) === 'mimetype'
            && substr($header, 38) === self::MIMETYPE;
        if (!$valid) {
            throw new EpubReadException('The new file of the book does not start with a stored "mimetype" entry.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY | \ZipArchive::CHECKCONS) !== true) {
            throw new EpubReadException('The new file of the book is not a consistent zip archive.');
        }
        try {
            $names = [];
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $names[] = $zip->getNameIndex($index);
            }
        } finally {
            $zip->close();
        }
        if ($names !== $expectedNames) {
            throw new EpubReadException('The new file of the book does not have the expected entries.');
        }
    }
}
