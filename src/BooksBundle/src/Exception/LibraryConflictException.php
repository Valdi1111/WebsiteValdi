<?php

namespace App\BooksBundle\Exception;

/**
 * A library cannot be added, renamed or deleted because of what is already there: another library with that name or on
 * that folder (or above or below it), books and shelves still in it. The message is meant for the user.
 */
class LibraryConflictException extends \RuntimeException
{
}
