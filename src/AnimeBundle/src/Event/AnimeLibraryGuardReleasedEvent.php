<?php

namespace App\AnimeBundle\Event;

/**
 * Dispatched by AnimeLibraryGuard when this process releases the guard (the outermost run only): what was decided
 * holding it is now committed, and may be told to the pages (DownloadEventPublisher).
 */
final class AnimeLibraryGuardReleasedEvent
{
}
