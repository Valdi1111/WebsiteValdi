<?php

namespace App\BooksBundle\Model;

/**
 * Mercure topic of the books site (an identifier for the hub only: it keeps the production host on dev too, and
 * assets/components/live/useBookUpdates.js repeats it). The one of the operations is in the CoreBundle (ActivitySite).
 */
class Channel
{

    /** The changes of the books of every library, for every reader (BooksTopicProvider): a page keeps the ones it shows */
    const string EVERY_LIBRARY = 'https://books.valdi.ovh/libraries';

}
