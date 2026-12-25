<?php

namespace App\BooksBundle\Exception;

/**
 * The folder of a library cannot be reached (its disk is not mounted, or the folder is gone), so nothing can be said
 * of its files. It is a BookFileNotFoundException too: whoever only needs the file handles both the same way, and
 * whoever tells the user what happened catches this one first.
 */
class LibraryUnavailableException extends BookFileNotFoundException
{
}
