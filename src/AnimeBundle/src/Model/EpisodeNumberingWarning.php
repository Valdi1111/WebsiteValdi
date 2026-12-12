<?php

namespace App\AnimeBundle\Model;

/**
 * Non-blocking remarks produced while numbering an episode (see EpisodeNumberCalculator::compute()).
 */
enum EpisodeNumberingWarning: string
{
    /** The provider episode number is not a number or a range: the offset was not applied */
    case unparsedEpisode = 'unparsed_episode';

    /** The file name has no "marker + number" token (e.g. "_Ep_03", "_OVA_01"): the name was kept as is */
    case missingMarker = 'missing_marker';

    /** The number in the file name differs from the provider episode number: the provider number won (offset only) */
    case fileNumberMismatch = 'file_number_mismatch';
}
