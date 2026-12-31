<?php

namespace App\BooksBundle\Model;

/**
 * The status filter of the lists of books (GET /books/all?status=). The first three are where the current user is in a
 * book, from the fraction of their progress, also in one that is missing.
 */
enum BookReadStatus: string
{
    /** No progress, or a fraction of 0 */
    case Unread = 'unread';
    /** A fraction above 0 and below 1 */
    case Reading = 'reading';
    /** A fraction of 1 ("Mark as read", or the last page reached) */
    case Read = 'read';
    /** Its file is gone from the disk (Book::isMissing()) */
    case Missing = 'missing';
}
