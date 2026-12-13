<?php

namespace App\AnimeBundle\Exception;

/**
 * A library cannot be used right now: the films library is not configured (ANIME_FILM_FOLDER is empty) or its folder
 * does not exist (an unmounted disk). Nothing is written there, and its folder is never created: like a busy library,
 * the operation is retried later (the 5-minute check tries the page again, the API answers 409, a download fails and
 * gets its automatic retry).
 */
class LibraryUnavailableException extends AnimeLibraryBusyException
{
}
