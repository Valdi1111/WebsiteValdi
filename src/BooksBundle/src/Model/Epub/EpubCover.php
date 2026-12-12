<?php

namespace App\BooksBundle\Model\Epub;

/**
 * The cover image of an EPUB: its entry in the archive, its media type and which rule found it.
 */
readonly class EpubCover
{
    /** Manifest item with the EPUB 3 "cover-image" property */
    public const string SOURCE_COVER_IMAGE = 'cover-image';
    /** EPUB 2 <meta name="cover"> naming a manifest item (or, in some files, its href) */
    public const string SOURCE_META = 'meta-cover';
    /** First image of the page the EPUB 2 guide marks as "cover" */
    public const string SOURCE_GUIDE_PAGE = 'guide-page';
    /** Image of the manifest with "cover" in its id or file name */
    public const string SOURCE_NAME = 'name';

    public function __construct(
        public string $path,
        public string $mediaType,
        public string $source,
    ) {
    }
}
