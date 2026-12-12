<?php

namespace App\BooksBundle\Exception;

/**
 * The EPUB editor refused a request: a file that cannot be edited, a book that cannot be opened (DRM, unsafe or too
 * many entries), a working copy whose package document no longer parses at Save. The message is meant for the user.
 */
class EditorException extends \RuntimeException
{
}
