<?php

namespace App\BooksBundle\Exception;

/**
 * A shelf cannot be created or renamed because another one already has its folder or its name. The message is meant for
 * the user.
 */
class ShelfConflictException extends \RuntimeException
{
}
