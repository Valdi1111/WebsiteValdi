<?php

namespace App\GamesBundle\Model\Timeline;

enum TimelineKind: string
{
    case Event = 'event';
    case Banner = 'banner';
}
