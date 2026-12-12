<?php

namespace App\BooksBundle\Model;

/**
 * Where the current user is in a book, from the fraction of their progress (GET /books/all?status=).
 */
enum BookReadStatus: string
{
    /** No progress, or a fraction of 0 */
    case Unread = 'unread';
    /** A fraction above 0 and below 1 */
    case Reading = 'reading';
    /** A fraction of 1 ("Mark as read", or the last page reached) */
    case Read = 'read';
}
