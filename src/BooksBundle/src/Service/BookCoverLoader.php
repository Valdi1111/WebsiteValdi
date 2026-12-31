<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Model\Epub\EpubArchive;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\Epub\EpubMetadataExtractor;
use App\BooksBundle\Service\Metadata\CoverStore;
use Liip\ImagineBundle\Binary\BinaryInterface;
use Liip\ImagineBundle\Binary\Loader\LoaderInterface;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Model\Binary;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * LiipImagine binary loader of the covers: the "path" it receives is the book id. It reads the cover entry
 * stored in BookMetadata (or finds it again when the file changed since), and serves it only when its bytes are a
 * JPEG, PNG, GIF or WebP image, whatever the manifest declares.
 *
 * It can also be the path of a cover in CoverStore ("shelves/5/{version}").
 */
#[AutoconfigureTag('liip_imagine.binary.loader', attributes: ['loader' => 'books.book_cover_loader'])]
class BookCoverLoader implements LoaderInterface
{
    private const int MAX_COVER_BYTES = 32 * 1024 * 1024;

    /** Real media type => format */
    private const array FORMATS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    public function __construct(
        private readonly BookRepository        $bookRepository,
        private readonly BookFileLocator       $locator,
        private readonly EpubMetadataExtractor $extractor,
        private readonly CoverStore            $covers,
    ) {
    }

    public function find($path): BinaryInterface
    {
        if (!ctype_digit((string) $path)) {
            // A JPEG (CoverImage)
            $content = $this->covers->read((string) $path) ?? throw new NotLoadableException(sprintf('Cover image not resolvable, "%s" not found', $path));

            return new Binary($content, 'image/jpeg', 'jpg');
        }
        $book = $this->bookRepository->find((int) $path);
        if (!$book) {
            throw new NotLoadableException(sprintf('Cover image not resolvable, book with id "%s" not found', $path));
        }

        try {
            $archive = EpubArchive::open($this->locator->locateBook($book));
        } catch (InvalidBookPathException|BookFileNotFoundException|EpubReadException $e) {
            throw new NotLoadableException(sprintf('Cover image not resolvable, the file of book "%s" cannot be opened: %s', $path, $e->getMessage()), 0, $e);
        }
        try {
            $entry = $book->getBookMetadata()?->getCoverPath();
            $content = $entry !== null ? $archive->read($entry, self::MAX_COVER_BYTES) : null;
            if ($content === null) {
                // No stored entry, or the file changed since the metadata were read
                $entry = $this->extractor->extract($archive)->cover?->path;
                $content = $entry !== null ? $archive->read($entry, self::MAX_COVER_BYTES) : null;
            }
        } catch (EpubReadException $e) {
            throw new NotLoadableException(sprintf('Cover image not resolvable for book "%s": %s', $path, $e->getMessage()), 0, $e);
        } finally {
            $archive->close();
        }
        if ($content === null) {
            throw new NotLoadableException(sprintf('Cover image not resolvable, book "%s" has no cover', $path));
        }

        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content);
        if (!is_string($mimeType) || !isset(self::FORMATS[$mimeType])) {
            throw new NotLoadableException(sprintf('Cover image of book "%s" is not a JPEG, PNG, GIF or WebP image (%s)', $path, $mimeType ?: 'unknown'));
        }

        return new Binary($content, $mimeType, self::FORMATS[$mimeType]);
    }
}
