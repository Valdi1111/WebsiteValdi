<?php

namespace App\BooksBundle\Exception;

/**
 * A folder cannot become a library: adding is switched off, or the folder is missing, not readable or outside the
 * folders of BOOKS_LIBRARY_ROOTS. The message is meant for the books admins, who are the only ones to get it.
 */
class InvalidLibraryFolderException extends \RuntimeException
{
}
