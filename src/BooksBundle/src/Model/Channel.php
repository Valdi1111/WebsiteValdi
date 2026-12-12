<?php

namespace App\BooksBundle\Model;

/**
 * Mercure topics of the library lists (identifiers for the hub only: they keep the production host on dev too, and
 * assets/components/library/list/useMercureTopic.js repeats them).
 */
class Channel
{

    const string LIBRARY_ALL = 'https://books.valdi.ovh/library/all';
    const string LIBRARY_SHELVES = 'https://books.valdi.ovh/library/shelves';
    const string LIBRARY_SHELVES_ID = 'https://books.valdi.ovh/library/shelves/%d';
    const string LIBRARY_NOT_IN_SHELVES = 'https://books.valdi.ovh/library/not-in-shelves';

    /**
     * URI templates granting all of the above in the Mercure cookie (BooksTopicProvider): "all", "shelves" and
     * "not-in-shelves", then every shelf. Simple expansions only, which Mercure 0.x matches; Mercure 1.x without the
     * 0.x compatibility needs URL patterns instead (see src/CoreBundle/src/Service/Mercure/README.md).
     */
    const string LIBRARY_LIST_TEMPLATE = 'https://books.valdi.ovh/library/{list}';
    const string LIBRARY_SHELF_TEMPLATE = 'https://books.valdi.ovh/library/shelves/{id}';

}