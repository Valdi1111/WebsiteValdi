<?php

namespace App\BooksBundle\Model;

/**
 * Whether the file of a book can be read now (`file_status` of a single book; BookFileLocator::status()).
 */
enum BookFileStatus: string
{
    case Available = 'available';
    /** The library is there, the file is not: it was moved, renamed or deleted */
    case Missing = 'missing';
    /** The folder of the library cannot be reached (a disk not mounted): the file may still be there */
    case LibraryUnavailable = 'library_unavailable';
}
