<?php

namespace App\CoreBundle\Model\FileManager;

/**
 * The colors of a tag: the names of the presets of Ant Design, which has a shade of each for the light and the dark theme.
 *
 * A new tag takes the first one with the fewest tags, so the ones next to each other here are easy to tell apart.
 */
enum FileTagColor: string
{
    case Blue = 'blue';
    case Green = 'green';
    case Orange = 'orange';
    case Magenta = 'magenta';
    case Cyan = 'cyan';
    case Purple = 'purple';
    case Gold = 'gold';
    case Red = 'red';
    case Lime = 'lime';
    case Geekblue = 'geekblue';
    case Volcano = 'volcano';
}
