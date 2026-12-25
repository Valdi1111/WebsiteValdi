<?php

namespace App\BooksBundle\Exception;

/**
 * The folder a shelf is asked for does not exist in the library. The message is meant for the user.
 */
class ShelfFolderNotFoundException extends \RuntimeException
{
}
