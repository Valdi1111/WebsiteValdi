<?php

namespace App\BooksBundle\Exception;

/**
 * An EPUB file that cannot be read: not a zip, no container.xml, no package document, or an entry too large to load.
 */
class EpubReadException extends \RuntimeException
{
}
