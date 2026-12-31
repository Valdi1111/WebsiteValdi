<?php

namespace App\GamesBundle\Message;

/**
 * A message whose handler asks a game API for one page of a long history: the pages follow the common pace of
 * PagePaceMiddleware, whoever asked for them (the nightly task, the button, or two users at the same time).
 */
interface PacedMessageInterface
{
    /**
     * Messages with the same key follow one another.
     */
    public static function getPaceKey(): string;
}
