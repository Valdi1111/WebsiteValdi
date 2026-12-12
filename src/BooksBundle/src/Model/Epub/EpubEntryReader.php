<?php

namespace App\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EpubReadException;

/**
 * Read access to the entries of an EPUB by their zip entry name, wherever they are: the .epub file itself
 * (EpubArchive) or the working copy of the editor (EpubWorkingCopy). EpubPackageReader reads the package document
 * through it.
 */
interface EpubEntryReader
{
    /**
     * Content of an entry, or null when it does not exist.
     *
     * @throws EpubReadException when the entry is larger than $maxBytes, or cannot be read
     */
    public function read(string $name, int $maxBytes = EpubArchive::MAX_TEXT_BYTES): ?string;

    /**
     * Whether the entry exists.
     */
    public function has(string $name): bool;
}
