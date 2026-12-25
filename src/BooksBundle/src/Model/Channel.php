<?php

namespace App\BooksBundle\Model;

/**
 * Mercure topics of the library lists (identifiers for the hub only: they keep the production host on dev too, and
 * assets/components/library/list/useMercureTopic.js repeats them). Every one names its library, so a page only hears of
 * the books of the library it shows; the ones with a "%d" are for sprintf().
 */
class Channel
{

    /** Every book of a library (library id) */
    const string LIBRARY_ALL = 'https://books.valdi.ovh/libraries/%d/all';
    /** The books of a shelf (library id, shelf id) */
    const string LIBRARY_SHELVES_ID = 'https://books.valdi.ovh/libraries/%d/shelves/%d';
    /** The books of a library that are in no shelf (library id) */
    const string LIBRARY_NOT_IN_SHELVES = 'https://books.valdi.ovh/libraries/%d/not-in-shelves';

    /**
     * URI templates granting all of the above, for every library, in the Mercure cookie (BooksTopicProvider): "all" and
     * "not-in-shelves", then every shelf. Simple expansions only (one path segment each), which Mercure 0.x matches;
     * Mercure 1.x without the 0.x compatibility needs URL patterns instead (see
     * src/CoreBundle/src/Service/Mercure/README.md).
     */
    const string LIBRARY_LIST_TEMPLATE = 'https://books.valdi.ovh/libraries/{library}/{list}';
    const string LIBRARY_SHELF_TEMPLATE = 'https://books.valdi.ovh/libraries/{library}/shelves/{id}';

}
