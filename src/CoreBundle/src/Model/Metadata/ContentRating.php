<?php

namespace App\CoreBundle\Model\Metadata;

/**
 * How explicit a series is, in the words of MangaBaka.
 */
enum ContentRating: string
{
    case Safe = 'safe';
    /** Nudity, without sex */
    case Suggestive = 'suggestive';
    /** Censored sex */
    case Erotica = 'erotica';
    /** Also a censored work for adults only */
    case Pornographic = 'pornographic';
}
