<?php

namespace App\AnimeBundle\Model\Library;

enum LibraryCheckStatus: string
{
    case ok = 'ok';
    /** The library folder cannot be read or is empty: the check stops instead of reporting every file as missing */
    case library_unreachable = 'library_unreachable';
    /** A season folder operation waits for its recovery: files can be at temporary names, the check stops */
    case operation_pending = 'operation_pending';
}
