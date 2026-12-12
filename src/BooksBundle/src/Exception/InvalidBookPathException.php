<?php

namespace App\BooksBundle\Exception;

/**
 * A book path that is not a plain relative path inside its library (absolute, with ".." segments, backslashes or NUL
 * bytes, or leading outside the library through a link), or that does not name an .epub file when one is required.
 */
class InvalidBookPathException extends \InvalidArgumentException
{
}
