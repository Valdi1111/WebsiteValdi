<?php

namespace App\GamesBundle\Message;

/**
 * As a string: the region key, which tells the tasks of the regions apart in the background jobs admin page. Some
 * regions have the same offset, so their rows would look the same.
 */
interface RegionalTaskMessageInterface extends TaskMessageInterface, \Stringable
{
    public function getTimezone(): string;
}
