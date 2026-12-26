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
     * On every update, next to the topics above: the one topic of the site's Mercure cookie (BooksTopicProvider). The hub
     * delivers a private update to a page when the cookie holds at least one of the topics of the update, so this one
     * opens every list of every library. No page listens to it.
     */
    const string EVERY_LIBRARY = 'https://books.valdi.ovh/libraries';

}
