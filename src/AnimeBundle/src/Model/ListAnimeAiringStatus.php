<?php

namespace App\AnimeBundle\Model;

/**
 * Whether the episodes of an anime are out, as the tracker says.
 */
enum ListAnimeAiringStatus: string
{
    case finished_airing = 'finished_airing';
    case currently_airing = 'currently_airing';
    case not_yet_aired = 'not_yet_aired';
    /** AniList only */
    case on_hiatus = 'on_hiatus';
    /** AniList only */
    case cancelled = 'cancelled';
}
